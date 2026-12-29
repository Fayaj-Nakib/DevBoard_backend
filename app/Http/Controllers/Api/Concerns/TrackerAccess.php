<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Record;
use App\Models\RecordType;
use App\Models\SavedView;
use App\Models\User;
use App\Models\Workspace;

/**
 * Access rules shared by every tracker endpoint:
 * - guests have no tracker access; owners, admins and members read and edit records;
 * - only owners and admins change a tracker's structure (fields, options, archive);
 * - every nested id must belong to its parent, otherwise 404 (an id from another workspace
 *   is indistinguishable from one that does not exist).
 */
trait TrackerAccess
{
    protected const TRACKER_MEMBERS = ['owner', 'admin', 'member'];

    protected const TRACKER_MANAGERS = ['owner', 'admin'];

    protected function trackerMember(Workspace $workspace): User
    {
        return $this->wsGate($workspace, self::TRACKER_MEMBERS);
    }

    protected function trackerManager(Workspace $workspace): User
    {
        return $this->wsGate($workspace, self::TRACKER_MANAGERS);
    }

    protected function typeIn(Workspace $workspace, RecordType $recordType): RecordType
    {
        abort_if($recordType->workspace_id !== $workspace->id, 404);

        return $recordType->loadMissing('fields');
    }

    protected function recordIn(RecordType $recordType, Record $record): Record
    {
        abort_if($record->record_type_id !== $recordType->id, 404);

        return $record;
    }

    /** Private views are visible to their creator only; shared views to every tracker member. */
    protected function viewIn(RecordType $recordType, SavedView $view, User $user): SavedView
    {
        abort_if($view->record_type_id !== $recordType->id || (! $view->is_shared && $view->user_id !== $user->id), 404);

        return $view;
    }
}
