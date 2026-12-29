<?php

namespace App\Records\Templates;

class GlobalScholarships extends TrackerTemplate
{
    public const STATUSES = ['Researching', 'Eligible', 'Preparing', 'Submitted', 'Interview', 'Awarded', 'Rejected', 'Not eligible', 'Withdrawn'];

    public const CLOSED = ['Awarded', 'Rejected', 'Not eligible', 'Withdrawn'];

    public const DOCUMENTS = ['CV', 'Transcript', 'Degree', 'Motivation letter', 'Research proposal', 'Recommendation 1',
        'Recommendation 2', 'Language certificate', 'Passport'];

    public const INTAKES = ['Fall 2027', 'Spring 2028', 'Fall 2028', 'Spring 2029'];

    public function key(): string
    {
        return 'global_scholarships';
    }

    public function name(): string
    {
        return 'Global Scholarships';
    }

    public function description(): string
    {
        return 'Scholarships with deadlines, funding and the documents each one needs.';
    }

    public function icon(): string
    {
        return 'trophy';
    }

    public function titleField(): string
    {
        return 'scholarship';
    }

    public function titleFields(): array
    {
        return ['scholarship', 'provider'];
    }

    public function dedupFields(): array
    {
        return ['provider', 'scholarship', 'intake'];
    }

    public function defaultProjectName(): string
    {
        return 'Application Preparation';
    }

    /** Documents options shared by "required" and "ready", so the two can be compared. */
    public static function documentOptions(array $labels = self::DOCUMENTS): array
    {
        return self::options('doc', $labels);
    }

    public function fields(string $currency): array
    {
        return [
            ['key' => 'scholarship', 'label' => 'Scholarship', 'type' => 'text', 'required' => true],
            ['key' => 'provider', 'label' => 'Provider', 'type' => 'text'],
            ['key' => 'country', 'label' => 'Country / region', 'type' => 'text'],
            ['key' => 'level', 'label' => 'Level', 'type' => 'select', 'config' => ['options' => self::options('level', ['Bachelor', 'Master', 'PhD', 'Postdoc', 'Short course'])]],
            ['key' => 'field_of_study', 'label' => 'Field of study', 'type' => 'text'],
            ['key' => 'intake', 'label' => 'Intake', 'type' => 'select', 'config' => ['options' => self::options('intake', self::INTAKES)]],
            ['key' => 'status', 'label' => 'Status', 'type' => 'select', 'config' => ['options' => self::options('status', self::STATUSES, self::CLOSED,
                colors: ['Researching' => 'gray', 'Eligible' => 'teal', 'Preparing' => 'blue', 'Submitted' => 'indigo', 'Interview' => 'purple',
                    'Awarded' => 'green', 'Rejected' => 'red', 'Not eligible' => 'gray', 'Withdrawn' => 'gray'])]],
            ['key' => 'deadline', 'label' => 'Deadline', 'type' => 'date', 'config' => ['dashboard' => true]],
            ['key' => 'internal_deadline', 'label' => 'My target date', 'type' => 'date', 'config' => ['dashboard' => true]],
            ['key' => 'result_expected', 'label' => 'Result expected', 'type' => 'date'],
            ['key' => 'funding_type', 'label' => 'Funding', 'type' => 'select', 'config' => ['options' => self::options('funding', ['Full', 'Partial', 'Tuition only', 'Stipend only'],
                colors: ['Full' => 'green', 'Partial' => 'amber', 'Tuition only' => 'blue', 'Stipend only' => 'teal'])]],
            ['key' => 'stipend', 'label' => 'Stipend', 'type' => 'money', 'config' => ['currency' => $currency, 'period' => 'month']],
            ['key' => 'tuition_coverage', 'label' => 'Tuition coverage', 'type' => 'select', 'config' => ['options' => self::options('tuition', ['Full', 'Partial', 'None'])]],
            ['key' => 'other_benefits', 'label' => 'Other benefits', 'type' => 'multi_select', 'config' => ['options' => self::options('benefit',
                ['Travel', 'Health insurance', 'Settling-in', 'Housing', 'Research allowance'])]],
            ['key' => 'application_fee', 'label' => 'Application fee', 'type' => 'money', 'config' => ['currency' => $currency]],
            ['key' => 'eligibility', 'label' => 'Eligibility notes', 'type' => 'long_text'],
            ['key' => 'language_req', 'label' => 'Language requirement', 'type' => 'text'],
            ['key' => 'documents_required', 'label' => 'Documents required', 'type' => 'multi_select', 'config' => ['options' => self::documentOptions()]],
            ['key' => 'documents_ready', 'label' => 'Documents ready', 'type' => 'multi_select', 'config' => ['options' => self::documentOptions()]],
            ['key' => 'referees', 'label' => 'Referees', 'type' => 'text'],
            ['key' => 'portal_url', 'label' => 'Portal URL', 'type' => 'url'],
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
            ['name' => 'Fully funded', 'filters' => self::all(self::rule('funding_type', 'is', self::ids($this->optionsOf('funding_type'), ['Full'])[0])),
                'sort' => [['field' => 'deadline', 'dir' => 'asc']]],
            ['name' => 'Missing documents', 'filters' => self::all($open, self::rule('documents_ready', 'not_superset_of_field', 'documents_required')),
                'sort' => [['field' => 'internal_deadline', 'dir' => 'asc'], ['field' => 'deadline', 'dir' => 'asc']]],
            ['name' => 'Submitted / awaiting result', 'filters' => self::all(self::rule('status', 'is_any_of', self::ids($status, ['Submitted', 'Interview']))),
                'sort' => [['field' => 'result_expected', 'dir' => 'asc']]],
            ['name' => 'Archive', 'filters' => self::all(self::rule('status', 'is_any_of', self::group($status, 'closed'))),
                'sort' => [['field' => '_updated_at', 'dir' => 'desc']]],
        ];
    }
}
