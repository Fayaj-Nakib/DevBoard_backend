<?php

namespace App\Records\Templates;

use App\Models\RecordType;

class JobApplications extends TrackerTemplate
{
    public const STAGES = ['Saved', 'Applied', 'Screening', 'Interviewing', 'Offer', 'Accepted', 'Rejected', 'Withdrawn', 'No response'];

    public const CLOSED_STAGES = ['Accepted', 'Rejected', 'Withdrawn', 'No response'];

    public function key(): string
    {
        return 'job_applications';
    }

    public function name(): string
    {
        return 'Job Applications';
    }

    public function description(): string
    {
        return 'Companies, roles and stages, with follow-ups and deadlines on your dashboard.';
    }

    public function icon(): string
    {
        return 'briefcase';
    }

    public function titleField(): string
    {
        return 'company';
    }

    public function titleFields(): array
    {
        return ['company', 'role'];
    }

    public function dedupFields(): array
    {
        return ['company', 'role', 'posting_url'];
    }

    public function defaultProjectName(): string
    {
        return 'Job search';
    }

    public function fields(string $currency): array
    {
        return [
            ['key' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true],
            ['key' => 'role', 'label' => 'Role', 'type' => 'text'],
            ['key' => 'stage', 'label' => 'Stage', 'type' => 'select', 'config' => ['options' => self::options('stage', self::STAGES, self::CLOSED_STAGES,
                colors: ['Saved' => 'gray', 'Applied' => 'blue', 'Screening' => 'teal', 'Interviewing' => 'purple', 'Offer' => 'amber',
                    'Accepted' => 'green', 'Rejected' => 'red', 'Withdrawn' => 'gray', 'No response' => 'gray'])]],
            ['key' => 'priority', 'label' => 'Priority', 'type' => 'select', 'config' => ['options' => self::options('priority', ['High', 'Medium', 'Low'],
                colors: ['High' => 'red', 'Medium' => 'amber', 'Low' => 'gray'])]],
            ['key' => 'applied_on', 'label' => 'Applied on', 'type' => 'date'],
            ['key' => 'next_action', 'label' => 'Next action', 'type' => 'text'],
            ['key' => 'follow_up_on', 'label' => 'Follow-up date', 'type' => 'date', 'config' => ['dashboard' => true]],
            ['key' => 'deadline', 'label' => 'Application deadline', 'type' => 'date', 'config' => ['dashboard' => true]],
            ['key' => 'posting_url', 'label' => 'Posting URL', 'type' => 'url'],
            ['key' => 'location', 'label' => 'Location', 'type' => 'text'],
            ['key' => 'country', 'label' => 'Country', 'type' => 'text'],
            ['key' => 'work_mode', 'label' => 'Work mode', 'type' => 'select', 'config' => ['options' => self::options('mode', ['On-site', 'Hybrid', 'Remote'])]],
            ['key' => 'employment_type', 'label' => 'Employment type', 'type' => 'select', 'config' => ['options' => self::options('employment',
                ['Full-time', 'Part-time', 'Contract', 'Internship', 'Working student'])]],
            ['key' => 'source', 'label' => 'Source', 'type' => 'select', 'config' => ['options' => self::options('source',
                ['LinkedIn', 'Company site', 'Referral', 'Recruiter', 'Job board', 'Other'])]],
            ['key' => 'salary_range', 'label' => 'Salary range', 'type' => 'money_range', 'config' => ['currency' => $currency, 'period' => 'year']],
            ['key' => 'compensation_notes', 'label' => 'Compensation notes', 'type' => 'long_text'],
            ['key' => 'visa_sponsorship', 'label' => 'Visa sponsorship', 'type' => 'select', 'config' => ['options' => self::options('visa', ['Yes', 'No', 'Unknown'],
                colors: ['Yes' => 'green', 'No' => 'red', 'Unknown' => 'gray'])]],
            ['key' => 'contact_name', 'label' => 'Contact', 'type' => 'text'],
            ['key' => 'contact_email', 'label' => 'Contact email', 'type' => 'email'],
            ['key' => 'cv_version', 'label' => 'CV/cover letter used', 'type' => 'text'],
            ['key' => 'interview_rounds', 'label' => 'Interview notes', 'type' => 'long_text'],
            ['key' => 'notes', 'label' => 'Notes', 'type' => 'long_text'],
        ];
    }

    /** Applied on is set to today when Stage first becomes Applied, if it is still empty. */
    public function derive(RecordType $type, array $before, array $after, string $today): array
    {
        $applied = 'opt_stage_applied';
        $live = $type->liveFields();
        if (($live['stage'] ?? null)?->type === 'select' && ($live['applied_on'] ?? null)?->type === 'date'
            && ($after['stage'] ?? null) === $applied && ($before['stage'] ?? null) !== $applied
            && empty($after['applied_on'])) {
            $after['applied_on'] = $today;
        }

        return $after;
    }

    public function views(): array
    {
        $stages = $this->optionsOf('stage');

        return [
            ['name' => 'Active pipeline', 'filters' => self::all(self::rule('stage', 'is_any_of', self::group($stages, 'open'))),
                'sort' => [['field' => 'stage', 'dir' => 'asc'], ['field' => 'follow_up_on', 'dir' => 'asc']]],
            ['name' => 'Follow-ups due', 'filters' => self::any(self::rule('follow_up_on', 'past_due'), self::rule('follow_up_on', 'within_next_days', 7)),
                'sort' => [['field' => 'follow_up_on', 'dir' => 'asc']]],
            ['name' => 'Applied in the last 30 days', 'filters' => self::all(self::rule('applied_on', 'within_last_days', 30)),
                'sort' => [['field' => 'applied_on', 'dir' => 'desc']]],
            ['name' => 'Offers', 'filters' => self::all(self::rule('stage', 'is_any_of', self::ids($stages, ['Offer', 'Accepted']))),
                'sort' => [['field' => '_updated_at', 'dir' => 'desc']]],
            ['name' => 'Archive', 'filters' => self::all(self::rule('stage', 'is_any_of', self::group($stages, 'closed'))),
                'sort' => [['field' => '_updated_at', 'dir' => 'desc']]],
        ];
    }
}
