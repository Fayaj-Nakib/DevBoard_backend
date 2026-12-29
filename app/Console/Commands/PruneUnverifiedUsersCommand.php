<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Remove abandoned sign-ups. Manual only (never scheduled) and a dry run unless --force.
 *
 * A user is eligible only if ALL of these hold:
 *  - the email address was never verified;
 *  - the account is older than the grace period (--days, default 14, minimum 7);
 *  - no API token was used during the grace period;
 *  - no row in any table that references users points at them (workspaces, memberships,
 *    tasks, comments, time logs, notifications, ...). The list of referencing tables is
 *    read from the database's foreign keys, so new tables are covered automatically.
 *
 * Anyone who owns, joined or created anything is kept, whatever their verification status.
 */
class PruneUnverifiedUsersCommand extends Command
{
    protected $signature = 'devboard:prune-unverified
        {--days=14 : Grace period in days since sign-up (minimum 7)}
        {--force : Delete. Without it the command only lists what would be removed}';

    protected $description = 'List (or, with --force, delete) unverified sign-ups that never used DevBoard';

    public function handle(): int
    {
        $days = (int) $this->option('days');
        if ($days < 7) {
            $this->error('The grace period must be at least 7 days.');

            return self::FAILURE;
        }
        if (DB::getDriverName() !== 'pgsql') {
            $this->error('This command needs PostgreSQL (it reads foreign keys from information_schema).');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $refs = $this->referencingColumns();

        $eligible = User::query()
            ->whereNull('email_verified_at')
            ->where('created_at', '<', $cutoff)
            ->orderBy('created_at')
            ->get()
            ->filter(fn (User $u) => $this->isAbandoned($u, $refs, $cutoff))
            ->values();

        $this->info(sprintf(
            '%d unverified account(s) older than %d days with no activity%s.',
            $eligible->count(), $days, $this->option('force') ? '' : ' (dry run: nothing deleted)',
        ));
        if ($eligible->isNotEmpty()) {
            $this->table(['id', 'email', 'signed up'], $eligible->map(fn (User $u) => [
                $u->id, $this->mask($u->email), $u->created_at?->toDateString(),
            ]));
        }

        if (! $this->option('force') || $eligible->isEmpty()) {
            return self::SUCCESS;
        }

        $deleted = 0;
        foreach ($eligible as $user) {
            DB::transaction(function () use ($user, $refs, $cutoff, &$deleted) {
                $fresh = User::query()->whereKey($user->id)->lockForUpdate()->first();
                // Re-check inside the transaction: the user may have verified or acted since.
                if (! $fresh || $fresh->email_verified_at !== null || ! $this->isAbandoned($fresh, $refs, $cutoff)) {
                    return;
                }
                $fresh->tokens()->delete();
                DB::table('password_reset_tokens')->where('email', $fresh->email)->delete();
                $fresh->delete();
                $deleted++;
            });
        }
        $this->info("Deleted {$deleted} account(s).");

        return self::SUCCESS;
    }

    /** @return Collection<int, object{table_name: string, column_name: string}> */
    private function referencingColumns(): Collection
    {
        return collect(DB::select(<<<'SQL'
            SELECT kcu.table_name, kcu.column_name
            FROM information_schema.referential_constraints rc
            JOIN information_schema.key_column_usage kcu
              ON kcu.constraint_name = rc.constraint_name AND kcu.constraint_schema = rc.constraint_schema
            JOIN information_schema.constraint_column_usage ccu
              ON ccu.constraint_name = rc.unique_constraint_name AND ccu.constraint_schema = rc.unique_constraint_schema
            WHERE ccu.table_name = 'users' AND ccu.column_name = 'id' AND kcu.table_schema = current_schema()
        SQL));
    }

    private function isAbandoned(User $user, Collection $refs, \DateTimeInterface $cutoff): bool
    {
        if ($user->tokens()->where('last_used_at', '>=', $cutoff)->exists()) {
            return false;
        }

        foreach ($refs as $ref) {
            if (DB::table($ref->table_name)->where($ref->column_name, $user->id)->exists()) {
                return false;
            }
        }

        return true;
    }

    private function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 2).'***@'.$domain;
    }
}
