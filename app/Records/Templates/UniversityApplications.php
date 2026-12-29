<?php

namespace App\Records\Templates;

class UniversityApplications extends TrackerTemplate
{
    public const STATUSES = ['Researching', 'Shortlisted', 'Preparing', 'Submitted', 'Interview', 'Admitted', 'Conditional offer', 'Waitlisted',
        'Accepted', 'Rejected', 'Declined', 'Withdrawn'];

    public const CLOSED = ['Accepted', 'Rejected', 'Declined', 'Withdrawn'];

    public function key(): string
    {
        return 'university_applications';
    }

    public function name(): string
    {
        return 'University Applications';
    }

    public function description(): string
    {
        return 'Programmes and universities with deadlines, fees, documents and linked scholarships.';
    }

    public function icon(): string
    {
        return 'school';
    }

    public function titleField(): string
    {
        return 'programme';
    }

    public function titleFields(): array
    {
        return ['programme', 'university'];
    }

    public function dedupFields(): array
    {
        return ['university', 'programme', 'intake'];
    }

    public function defaultProjectName(): string
    {
        return 'Application Preparation';
    }

    public function fields(string $currency): array
    {
        $documents = GlobalScholarships::documentOptions([...GlobalScholarships::DOCUMENTS, 'Portfolio', 'Writing sample']);

        return [
            ['key' => 'programme', 'label' => 'Programme', 'type' => 'text', 'required' => true],
            ['key' => 'university', 'label' => 'University', 'type' => 'text'],
            ['key' => 'degree', 'label' => 'Degree', 'type' => 'select', 'config' => ['options' => self::options('degree', ['BSc', 'MSc', 'MA', 'MBA', 'PhD', 'Other'])]],
            ['key' => 'country', 'label' => 'Country', 'type' => 'text'],
            ['key' => 'city', 'label' => 'City', 'type' => 'text'],
            ['key' => 'intake', 'label' => 'Intake', 'type' => 'select', 'config' => ['options' => self::options('intake', GlobalScholarships::INTAKES)]],
            ['key' => 'status', 'label' => 'Status', 'type' => 'select', 'config' => ['options' => self::options('status', self::STATUSES, self::CLOSED,
                colors: ['Researching' => 'gray', 'Shortlisted' => 'teal', 'Preparing' => 'blue', 'Submitted' => 'indigo', 'Interview' => 'purple',
                    'Admitted' => 'green', 'Conditional offer' => 'amber', 'Waitlisted' => 'orange', 'Accepted' => 'green', 'Rejected' => 'red',
                    'Declined' => 'gray', 'Withdrawn' => 'gray'])]],
            ['key' => 'deadline', 'label' => 'Application deadline', 'type' => 'date', 'config' => ['dashboard' => true]],
            ['key' => 'internal_deadline', 'label' => 'My target date', 'type' => 'date', 'config' => ['dashboard' => true]],
            ['key' => 'decision_expected', 'label' => 'Decision expected', 'type' => 'date'],
            ['key' => 'tuition_per_year', 'label' => 'Tuition per year', 'type' => 'money', 'config' => ['currency' => $currency, 'period' => 'year']],
            ['key' => 'application_fee', 'label' => 'Application fee', 'type' => 'money', 'config' => ['currency' => $currency]],
            ['key' => 'fee_waiver', 'label' => 'Fee waiver', 'type' => 'checkbox'],
            ['key' => 'language_req', 'label' => 'Language requirement', 'type' => 'text'],
            ['key' => 'gre_gmat', 'label' => 'GRE/GMAT', 'type' => 'select', 'config' => ['options' => self::options('gre', ['Required', 'Optional', 'Not required'])]],
            ['key' => 'documents_required', 'label' => 'Documents required', 'type' => 'multi_select', 'config' => ['options' => $documents]],
            ['key' => 'documents_ready', 'label' => 'Documents ready', 'type' => 'multi_select', 'config' => ['options' => $documents]],
            ['key' => 'portal_url', 'label' => 'Portal URL', 'type' => 'url'],
            ['key' => 'ranking_notes', 'label' => 'Why this programme', 'type' => 'long_text'],
            ['key' => 'notes', 'label' => 'Notes', 'type' => 'long_text'],
        ];
    }

    public function views(): array
    {
        $status = $this->optionsOf('status');
        $open = self::rule('status', 'is_any_of', self::group($status, 'open'));

        return [
            ['name' => 'Deadlines (next 60 days)', 'filters' => self::all($open, self::rule('deadline', 'within_next_days', 60)),
                'sort' => [['field' => 'deadline', 'dir' => 'asc']]],
            ['name' => 'Shortlist', 'filters' => self::all(self::rule('status', 'is_any_of', self::ids($status, ['Researching', 'Shortlisted']))),
                'sort' => [['field' => 'deadline', 'dir' => 'asc']]],
            ['name' => 'Submitted', 'filters' => self::all(self::rule('status', 'is_any_of', self::ids($status, ['Submitted', 'Interview']))),
                'sort' => [['field' => 'decision_expected', 'dir' => 'asc']]],
            ['name' => 'Offers', 'filters' => self::all(self::rule('status', 'is_any_of', self::ids($status, ['Admitted', 'Conditional offer', 'Accepted']))),
                'sort' => [['field' => '_updated_at', 'dir' => 'desc']]],
            ['name' => 'Missing documents', 'filters' => self::all($open, self::rule('documents_ready', 'not_superset_of_field', 'documents_required')),
                'sort' => [['field' => 'internal_deadline', 'dir' => 'asc'], ['field' => 'deadline', 'dir' => 'asc']]],
            ['name' => 'Archive', 'filters' => self::all(self::rule('status', 'is_any_of', self::group($status, 'closed'))),
                'sort' => [['field' => '_updated_at', 'dir' => 'desc']]],
        ];
    }
}
