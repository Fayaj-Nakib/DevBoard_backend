<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Workspace extends Model
{
    /** A new workspace owned by $user (also recorded as its owner member). */
    public static function createOwnedBy(User $user, string $name): self
    {
        $workspace = self::create(['name' => $name, 'owner_id' => $user->id]);
        WorkspaceMember::create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'role' => 'owner']);

        return $workspace;
    }

    use HasFactory, HasSlug, HasUuid;

    protected $fillable = ['name', 'slug', 'owner_id', 'require_2fa'];

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug');
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members()
    {
        return $this->hasMany(WorkspaceMember::class);
    }

    public function projects()
    {
        return $this->hasMany(Project::class);
    }

    public function activityLogs()
    {
        return $this->hasMany(ActivityLog::class);
    }

    public function labels()
    {
        return $this->hasMany(Label::class);
    }

    public function webhooks()
    {
        return $this->hasMany(Webhook::class);
    }

    public function githubIntegration()
    {
        return $this->hasOne(GitHubIntegration::class);
    }

    public function userRole(User $user): ?string
    {
        return $this->members()
            ->where('user_id', $user->id)
            ->value('role');
    }
}
