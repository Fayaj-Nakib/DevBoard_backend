<?php

namespace Tests\Feature\Concerns;

use App\Models\RecordType;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;

/** Synthetic workspaces and a small job-applications-like tracker for tracker tests. */
trait BuildsTrackers
{
    protected function workspaceWith(array $roles): array
    {
        $users = [];
        foreach ($roles as $role) {
            $users[$role] = User::factory()->create(['name' => "Synthetic {$role}"]);
        }
        $workspace = Workspace::factory()->create(['owner_id' => $users[$roles[0]]->id]);
        foreach ($users as $role => $user) {
            WorkspaceMember::create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'role' => $role]);
        }

        return [$workspace, $users];
    }

    protected function base(Workspace $workspace, ?RecordType $type = null, string $suffix = ''): string
    {
        return "/api/workspaces/{$workspace->id}/record-types".($type ? "/{$type->id}" : '').$suffix;
    }

    /** A tracker with one field of every type. Returns the record type with fields loaded. */
    protected function jobTracker(Workspace $workspace, User $owner): RecordType
    {
        $response = $this->actingAs($owner)->postJson($this->base($workspace), [
            'name' => 'Job Applications',
            'title_field_key' => 'company',
            'dedup_fields' => ['company', 'role', 'posting_url'],
            'fields' => [
                ['key' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true],
                ['key' => 'role', 'label' => 'Role', 'type' => 'text'],
                ['key' => 'stage', 'label' => 'Stage', 'type' => 'select', 'config' => ['options' => [
                    ['id' => 'opt_saved', 'label' => 'Saved', 'group' => 'open'],
                    ['id' => 'opt_applied', 'label' => 'Applied', 'group' => 'open'],
                    ['id' => 'opt_interview', 'label' => 'Interviewing', 'group' => 'open'],
                    ['id' => 'opt_offer', 'label' => 'Offer', 'group' => 'open'],
                    ['id' => 'opt_rejected', 'label' => 'Rejected', 'group' => 'closed'],
                ]]],
                ['key' => 'tags', 'label' => 'Tags', 'type' => 'multi_select', 'config' => ['options' => [
                    ['id' => 'opt_remote', 'label' => 'Remote'], ['id' => 'opt_visa', 'label' => 'Visa'], ['id' => 'opt_referral', 'label' => 'Referral'],
                ]]],
                ['key' => 'applied_on', 'label' => 'Applied on', 'type' => 'date'],
                ['key' => 'follow_up_on', 'label' => 'Follow-up', 'type' => 'date'],
                ['key' => 'salary', 'label' => 'Salary', 'type' => 'money_range'],
                ['key' => 'fee', 'label' => 'Fee', 'type' => 'money', 'config' => ['currency' => 'EUR']],
                ['key' => 'rounds', 'label' => 'Rounds', 'type' => 'number'],
                ['key' => 'remote', 'label' => 'Remote OK', 'type' => 'checkbox'],
                ['key' => 'posting_url', 'label' => 'Posting URL', 'type' => 'url'],
                ['key' => 'contact_email', 'label' => 'Contact email', 'type' => 'email'],
                ['key' => 'notes', 'label' => 'Notes', 'type' => 'long_text'],
            ],
        ])->assertCreated();

        return RecordType::with('fields')->findOrFail($response->json('id'));
    }

    protected function addRecord(Workspace $workspace, RecordType $type, User $user, array $values, ?string $externalId = null): array
    {
        return $this->actingAs($user)->postJson($this->base($workspace, $type, '/records'), array_filter([
            'values' => $values, 'external_id' => $externalId,
        ], fn ($v) => $v !== null))->assertCreated()->json();
    }
}
