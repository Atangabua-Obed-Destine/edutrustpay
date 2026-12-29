@extends('layouts.console')

@section('title', __('Activity'))
@section('subtitle', __('Who did what in this console, newest first'))

@section('header-actions')
    <x-print-button />
@endsection

@php
    // Called by what the entry is about: a record reads the same in either panel.
    $things = fn (array $words) => [
        'Institution' => $words['a_one'], 'Finding' => __('an item to look into'), 'PeriodReport' => __('a monthly report'),
        'InstitutionCapability' => __('what :a_one sends', $words), 'RegulationMapping' => __('a fee matching'), 'InstitutionCredential' => __('a connection key'),
        'User' => __('a person'), 'Body' => __('an organisation'), 'Role' => __('a role'), 'Regulation' => __('a rule'),
        'ComplianceCase' => __('a follow-up'), 'RegulationWaiver' => __('a waiver'), 'RegulationAttestation' => __('a rule confirmation'),
        'OnboardingStep' => __('a getting-started step'), 'InstitutionNote' => __('a note on :a_one', $words), 'BudgetSheet' => __('a budget sheet'),
        'IndicatorDataset' => __('a statistics form'), 'Indicator' => __('a line of a statistics form'), 'IndicatorDatasetAssignment' => __('who fills a statistics form'),
        'IndicatorValidationRule' => __('a check on a statistics form'), 'ComputedIndicator' => __('a rate worked out from a statistics form'), 'AccountMapping' => __('an account matching'),
    ];

    /** The entry as one plain sentence, after the person's name. */
    $describe = function ($entry) use ($things, $about) {
        $type = class_basename((string) $entry->model_type);
        $school = $about->institutionName($entry);
        $words = $about->words($entry);
        // For an institution itself its name says it: "changed the details of St Jerome".
        $thing = $type === 'Institution' && $school ? $school : ($things($words)[$type] ?? __('a record'));
        $month = isset($entry->new_values['period']) && is_string($entry->new_values['period']) ? period_text($entry->new_values['period']) : null;
        $of = $school && ($type !== 'Institution' || str_contains($entry->action, '.')) ? ' '.__('of :school', ['school' => $school]) : '';
        $for = $month ? ' '.__('for :month', ['month' => $month]) : '';
        // What a page or a file about several of them covered. An older entry does not say, and then nothing is claimed.
        $which = $about->which($entry);
        $covered = $for.($which ? ': '.$which : '');

        return match ($entry->action) {
            'auth.login' => __('signed in'),
            'auth.logout' => __('signed out'),
            'auth.wrong_address' => __('was turned away at another organisation\'s address'),
            'daybook.viewed' => __('opened the daybook').$of.$for,
            'staff.viewed' => __('opened the staff list').$of.$for,
            'daybook.exported' => __('downloaded the daybook').$of.$for,
            'staff.exported' => __('downloaded the staff list').$of.$for,
            'all_staff.viewed' => ($which ? __('opened the staff lists of :which', ['which' => $which]) : __('opened the page of staff lists')).$for,
            'all_staff.exported' => ($which ? __('downloaded the staff lists of :which', ['which' => $which]) : __('downloaded staff lists')).$for,
            'people.exported' => __('downloaded Pupils and staff').$covered,
            'budget.exported' => __('downloaded the budget sheet').$of.$for,
            'indicator.entered' => __('typed in statistics').$of.$for,
            'indicator.exported', 'indicator.analysis_exported', 'indicator.dhis2_exported' => __('downloaded statistics').$covered,
            'indicator.assigned' => __('changed who fills a statistics form'),
            'indicator.starter_loaded' => __('loaded a ready-made statistics form'),
            'indicator.starter_updated' => __('brought a ready-made statistics form up to date'),
            'indicator.rule_added' => __('added a check to a statistics form'),
            'indicator.rule_removed' => __('removed a check from a statistics form'),
            'consolidation.exported' => __('downloaded All :many together', $words).$covered,
            'daybook_comparison.exported' => __('downloaded Compare :many', $words).$covered,
            'budgets_compared.exported' => __('downloaded Budgets compared').$covered,
            'owed.exported' => __('downloaded What is owed').$covered,
            'viewed' => $type === 'Institution' ? __('opened the page of :school', ['school' => $thing]) : __('opened :thing', ['thing' => $thing]).$of.$for,
            'finding.asked' => __('asked about an item to look into').$of.$for,
            'credential.issued' => __('issued a connection key').$of,
            'credential.rotated' => __('replaced a connection key').$of,
            'credential.revoked' => __('revoked a connection key').$of,
            'user.invited' => __('invited someone'),
            'user.created' => __('gave someone an account'),
            'user.password_set' => __('set a password for someone'),
            'user.password_changed' => __('changed their own password'),
            'user.roles_changed' => __('changed what someone may do'),
            'user.invite_accepted' => __('accepted their invitation'),
            'role.permissions_changed' => __('changed what a role may do'),
            'platform.installed' => __('installed the console'),
            'institution.moved' => $about->moved($entry),
            'goods.ordered' => trans_choice('{1}ordered 1 product to be sent from :from to :to|[2,*]ordered :count products to be sent from :from to :to', (int) ($entry->new_values['products'] ?? 1), ['count' => (int) ($entry->new_values['products'] ?? 1), 'from' => $entry->new_values['from'] ?? '?', 'to' => $entry->new_values['to'] ?? '?']),
            'goods.withdrawn' => __('withdrew the order of goods from :from to :to', ['from' => $entry->new_values['from'] ?? '?', 'to' => $entry->new_values['to'] ?? '?']),
            'finding.asked_again' => __('asked again about figures that changed after the answer').$of.$for,
            'finding.changed_since_asked' => __('put an item to look into back to “not asked”: its figures changed after the :one was asked', $words).$of.$for,
            'created' => __('added :thing', ['thing' => $thing]).$of,
            'updated' => match (true) {
                $type === 'Finding' => __('answered an item to look into'),
                $type === 'Institution' && $school !== null => __('changed the details of :school', ['school' => $school]),
                default => __('changed :thing', ['thing' => $thing]),
            }.$of,
            'deleted' => __('removed :thing', ['thing' => $thing]).$of,
            // An answer to a finding is recorded by what was answered: finding.explained, finding.resolved.
            default => \App\Services\Warehouse\Diary::sentence($entry) ?? (str_starts_with($entry->action, 'finding.') ? __('answered an item to look into').$of : str_replace(['.', '_'], ' ', $entry->action).$of),
        };
    };
@endphp

@section('content')

    <p class="mb-4 max-w-3xl text-sm text-ink-soft">{{ __('Every sign-in, every opening of a daybook or staff list, every download, answer and change is recorded here with the person\'s name. Nothing can be removed from it.') }}</p>

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3 rounded border border-rule bg-surface px-4 py-3 text-sm">
        <div>
            <label for="who" class="block text-xs font-medium text-ink-muted">{{ __('Person') }}</label>
            <select id="who" name="who" class="mt-1 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                <option value="">{{ __('Everyone') }}</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected($filters['who'] === (string) $person->id)>{{ $person->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="kind" class="block text-xs font-medium text-ink-muted">{{ __('What') }}</label>
            <select id="kind" name="kind" class="mt-1 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                @foreach (['' => __('Everything'), 'signins' => __('Sign-ins'), 'opened' => __('Pages opened'), 'downloads' => __('Downloads'), 'changes' => __('Changes and answers')] + (\App\Support\Sector::isBusiness() ? ['warehouse' => __('Warehouse and goods')] : []) + ['keys' => __('Connection keys'), 'people' => __('People and roles')] as $key => $label)
                    <option value="{{ $key }}" @selected($filters['kind'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        @if ($institutions->count() > 1)
            <div class="max-w-full">
                <label for="school" class="block text-xs font-medium text-ink-muted">{{ __(':One', institution_words()) }}</label>
                <select id="school" name="school" class="mt-1 max-w-full rounded border border-rule-strong bg-surface py-1.5 text-sm">
                    <option value="">{{ __('All :many', institution_words()) }}</option>
                    @foreach ($institutions as $option)
                        <option value="{{ $option->uuid }}" @selected($filters['school'] === $option->uuid)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <label class="flex items-center gap-2 pb-1.5 text-ink-soft">
            <input type="checkbox" name="system" value="1" @checked($filters['system']) class="rounded border-rule-strong">
            {{ __('Include what the console did by itself') }}
        </label>
        <button type="submit" class="rounded bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Show') }}</button>
    </form>

    <div class="overflow-x-auto rounded border border-rule">
        <table class="stack min-w-full divide-y divide-rule text-sm">
            <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-2 font-semibold">{{ __('When') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ __('Who') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ __('What') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-rule bg-surface">
                @forelse ($entries as $entry)
                    <tr>
                        <td class="whitespace-nowrap px-4 py-2 text-xs text-ink-muted">{{ local_time($entry->created_at, 'j M Y, H:i') }}</td>
                        <td class="whitespace-nowrap px-4 py-2 font-medium text-ink">{{ $entry->user?->name ?? __('the console') }}</td>
                        <td class="px-4 py-2 text-ink-soft">{{ $describe($entry) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="px-4 py-6 text-center text-sm italic text-ink-muted">{{ $filters === ['who' => '', 'kind' => '', 'school' => '', 'system' => false] ? __('Nothing recorded yet.') : __('Nothing matches what you chose above.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $entries->links() }}</div>

@endsection
