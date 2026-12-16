@php $title = t('insurance.title'); @endphp
<x-layouts.app :title="$title">
    <x-page-header :title="t('insurance.title')" :subtitle="t('insurance.subtitle')">
        <x-slot:actions>
            @can('insurance.manage')
                <x-btn variant="outlined" icon="user-plus" x-data x-on:click="$dispatch('open-modal','enroll')">{{ t('insurance.enroll') }}</x-btn>
                <x-btn variant="outlined" icon="document-plus" x-data x-on:click="$dispatch('open-modal','claim')">{{ t('insurance.fileClaim') }}</x-btn>
                <x-btn icon="plus" x-data x-on:click="$dispatch('open-modal','contrib')">{{ t('insurance.recordContribution') }}</x-btn>
            @endcan
        </x-slot:actions>
    </x-page-header>
    <div class="grid gap-4 sm:grid-cols-3">
        <x-stat tone="tertiary" :label="t('insurance.totalContributions')" :value="money($summary['contributions'], true)" />
        <x-stat tone="neutral" :label="t('insurance.totalClaims')" :value="money($summary['claimsPaid'], true)" />
        <x-stat tone="secondary" :label="t('insurance.activeCoverage')" :value="$summary['covered']" />
    </div>

    <x-card class="mt-4" flush>
        <x-tabs :current="$tab" :items="[['key'=>'accounts','label'=>t('savings.accounts'),'count'=>$accounts->total()],['key'=>'claims','label'=>t('nav.claims'),'count'=>$claims->total()]]" />
        <div class="p-4">
            @include('partials.toolbar')
            @if ($tab === 'accounts')
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-neutral-200 text-left text-[11px] uppercase tracking-wide text-neutral-500">
                        <th class="px-2 py-2.5">{{ t('common.member') }}</th>
                        <th class="px-2 py-2.5">{{ t('insurance.planName') }}</th>
                        <th class="px-2 py-2.5 text-right">{{ t('insurance.monthlyContribution') }}</th>
                        <th class="px-2 py-2.5 text-right">{{ t('insurance.coverageAmount') }}</th>
                        <th class="px-2 py-2.5 text-right">{{ t('insurance.totalContributions') }}</th>
                        <th class="px-2 py-2.5">{{ t('common.status') }}</th>
                        <th></th>
                    </tr></thead>
                    <tbody class="divide-y divide-neutral-100">
                        @forelse ($accounts as $a)
                            <tr>
                                <td class="px-2 py-2.5 text-[13px] font-medium">{{ $a->member?->full_name ?? '—' }}</td>
                                <td class="px-2 py-2.5 text-[13px]">{{ $a->plan_name }}</td>
                                <td class="px-2 py-2.5 text-right">{{ money($a->monthly_contribution) }}</td>
                                <td class="px-2 py-2.5 text-right">{{ money($a->coverage_amount) }}</td>
                                <td class="px-2 py-2.5 text-right">{{ money($a->total_contributed ?? 0) }}</td>
                                <td class="px-2 py-2.5"><x-status :status="$a->status" /></td>
                                <td class="px-2 py-2.5 text-right"><x-row-actions :delete="route('admin.insurance.accounts.destroy', $a)" /></td>
                            </tr>
                        @empty
                            <tr><td colspan="7"><x-empty :title="t('common.noData')" /></td></tr>
                        @endforelse
                    </tbody>
                </table>
                @if ($accounts->hasPages())<div class="pt-3">{{ $accounts->links() }}</div>@endif
            @else
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-neutral-200 text-left text-[11px] uppercase tracking-wide text-neutral-500">
                        <th class="px-2 py-2.5">{{ t('insurance.claimNumber') }}</th><th class="px-2 py-2.5">{{ t('common.member') }}</th>
                        <th class="px-2 py-2.5">{{ t('insurance.claimType') }}</th><th class="px-2 py-2.5 text-right">{{ t('insurance.amountRequested') }}</th>
                        <th class="px-2 py-2.5">{{ t('common.status') }}</th><th></th></tr></thead>
                    <tbody class="divide-y divide-neutral-100">
                        @forelse ($claims as $c)
                            <tr>
                                <td class="px-2 py-2.5 font-medium text-primary-700">{{ $c->claim_number }}</td>
                                <td class="px-2 py-2.5 text-[13px]">{{ $c->member?->full_name ?? '—' }}</td>
                                <td class="px-2 py-2.5"><x-badge tone="neutral">{{ $c->claim_type }}</x-badge></td>
                                <td class="px-2 py-2.5 text-right">{{ money($c->amount_requested) }}</td>
                                <td class="px-2 py-2.5"><x-status :status="$c->status" :label="t('insurance.claimStatus.'.$c->status)" /></td>
                                <td class="px-2 py-2.5 text-right">
                                    @can('insurance.manage')
                                        <div class="flex items-center justify-end gap-1">
                                            @if (in_array($c->status, ['submitted','under_review']))
                                                <form method="POST" action="{{ route('admin.insurance.claims.decide', $c) }}" onsubmit="return confirm(@js(t('insurance.confirmReject')))"><input type="hidden" name="decision" value="reject">@csrf<button class="k-btn k-btn-outlined k-btn-sm">{{ t('common.reject') }}</button></form>
                                                <form method="POST" action="{{ route('admin.insurance.claims.decide', $c) }}" onsubmit="return confirm(@js(t('insurance.confirmApprove', ['amount' => money($c->amount_requested)])))"><input type="hidden" name="decision" value="approve">@csrf<button class="k-btn k-btn-primary k-btn-sm">{{ t('common.approve') }}</button></form>
                                            @elseif ($c->status === 'approved')
                                                <form method="POST" action="{{ route('admin.insurance.claims.decide', $c) }}" onsubmit="return confirm(@js(t('insurance.confirmPaid', ['amount' => money($c->amount_approved)])))"><input type="hidden" name="decision" value="pay">@csrf<button class="k-btn k-btn-primary k-btn-sm">{{ t('insurance.markPaid') }}</button></form>
                                            @endif
                                            @if ($c->status !== 'paid')<x-row-actions :delete="route('admin.insurance.claims.destroy', $c)" :deleteLabel="t('common.cancel')" />@endif
                                        </div>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6"><x-empty :title="t('common.noData')" /></td></tr>
                        @endforelse
                    </tbody>
                </table>
                @if ($claims->hasPages())<div class="pt-3">{{ $claims->links() }}</div>@endif
            @endif
        </div>
    </x-card>

    <x-modal name="enroll" :title="t('insurance.enroll')">
        <form method="POST" action="{{ route('admin.insurance.accounts.store') }}" class="grid gap-4">@csrf
            <x-field :label="t('common.member')">
                <x-member-select name="member_id" :options="$uninsured->map(fn ($m) => ['id' => $m->id, 'label' => $m->full_name.' — '.$m->member_number])" />
            </x-field>
            <x-field :label="t('insurance.planName')"><x-input name="plan_name" required maxlength="120" /></x-field>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-field :label="t('insurance.monthlyContribution')"><x-input type="number" name="monthly_contribution" min="1" step="1" required /></x-field>
                <x-field :label="t('insurance.coverageAmount')"><x-input type="number" name="coverage_amount" min="1" step="1" required /></x-field>
            </div>
            <x-field :label="t('insurance.startDate')"><x-input type="date" name="start_date" required value="{{ now()->toDateString() }}" /></x-field>
            <button class="k-btn k-btn-primary">{{ t('common.save') }}</button>
        </form>
    </x-modal>
    <x-modal name="contrib" :title="t('insurance.recordContribution')">
        <form method="POST" action="{{ route('admin.insurance.contribute') }}" class="grid gap-4">@csrf
            @if ($insured->isEmpty())<p class="rounded-md bg-amber-50 px-3 py-2 text-[13px] text-amber-800">{{ t('insurance.enrollFirst') }}</p>@endif
            <x-field :label="t('common.member')">
                <x-member-select name="insurance_account_id" :options="$insured->map(fn ($a) => ['id' => $a->id, 'label' => $a->member->full_name.' — '.$a->member->member_number])" />
            </x-field>
            <x-field :label="t('common.amount')"><x-input type="number" name="amount" value="20000" /></x-field>
            <x-field :label="t('reports.period')"><x-input type="month" name="period" value="{{ now()->format('Y-m') }}" /></x-field>
            <button class="k-btn k-btn-primary">{{ t('common.submit') }}</button>
        </form>
    </x-modal>
    <x-modal name="claim" :title="t('insurance.fileClaim')">
        <form method="POST" action="{{ route('admin.insurance.claims.store') }}" class="grid gap-4">@csrf
            @if ($insured->isEmpty())<p class="rounded-md bg-amber-50 px-3 py-2 text-[13px] text-amber-800">{{ t('insurance.enrollFirst') }}</p>@endif
            <x-field :label="t('common.member')">
                <x-member-select name="member_id" :options="$insured->map(fn ($a) => ['id' => $a->member_id, 'label' => $a->member->full_name.' — '.$a->member->member_number])" />
            </x-field>
            <x-field :label="t('insurance.claimType')"><x-select name="claim_type"><option>Medical</option><option>Funeral</option><option>Property loss</option><option>Disability</option></x-select></x-field>
            <x-field :label="t('insurance.amountRequested')"><x-input type="number" name="amount_requested" /></x-field>
            <x-field :label="t('common.description')"><x-input name="description" /></x-field>
            <button class="k-btn k-btn-primary">{{ t('common.submit') }}</button>
        </form>
    </x-modal>
</x-layouts.app>
