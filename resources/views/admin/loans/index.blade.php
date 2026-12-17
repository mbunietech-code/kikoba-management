@php $title = t('loans.title'); @endphp
<x-layouts.app :title="$title">
    <x-page-header :title="t('loans.title')" :subtitle="t('loans.subtitle')">
        <x-slot:actions>
            <x-btn variant="outlined" :href="route('admin.products.index')" icon="rectangle-stack">{{ t('nav.loanProducts') }}</x-btn>
            @can('loans.apply')<x-btn icon="plus" x-data x-on:click="$dispatch('open-modal','loan')">{{ t('loans.newApplication') }}</x-btn>@endcan
        </x-slot:actions>
    </x-page-header>

    <div class="grid gap-4 lg:grid-cols-[1fr_1fr_1fr_280px]">
        <x-stat :label="t('dashboard.totalLoans')" :value="money($summary['disbursed'], true)" />
        <x-stat tone="neutral" :label="t('dashboard.outstandingLoans')" :value="money($summary['outstanding'], true)" />
        <x-stat tone="neutral" :label="t('nav.overdue')" :value="money($summary['overdue'], true)" />
        <x-card>
            <x-card-header :title="t('dashboard.loanStatus')" />
            <div class="h-44">
                <canvas x-chart="{ type: 'doughnut', labels: @js($summary['byStatus']->keys()->map(fn($k) => t('loans.status.'.$k))->values()), data: @js($summary['byStatus']->values()) }"></canvas>
            </div>
        </x-card>
    </div>

    <x-card class="mt-4" flush>
        <x-tabs :current="$tab" :items="collect(['all','applications','active','overdue','completed'])->map(fn($k) => ['key' => $k, 'label' => $k === 'all' ? t('common.all') : t('nav.'.$k)])->all()" />
        <div class="p-3">@include('partials.toolbar')</div>
        <table class="w-full text-sm">
            <thead><tr class="border-b border-neutral-200 text-left text-[11px] uppercase tracking-wide text-neutral-500">
                <th class="px-4 py-3">{{ t('loans.loanNumber') }}</th><th class="px-4 py-3">{{ t('common.member') }}</th>
                <th class="px-4 py-3">{{ t('loans.product') }}</th><th class="px-4 py-3 text-right">{{ t('loans.principal') }}</th>
                <th class="px-4 py-3">{{ t('loans.amountPaid') }}</th><th class="px-4 py-3 text-right">{{ t('loans.outstanding') }}</th>
                <th class="px-4 py-3">{{ t('loans.nextPayment') }}</th>
                <th class="px-4 py-3">{{ t('common.status') }}</th></tr></thead>
            <tbody class="divide-y divide-neutral-100">
                @forelse ($loans as $l)
                    <tr class="cursor-pointer hover:bg-neutral-50" onclick="window.location='{{ route('admin.loans.show', $l) }}'">
                        <td class="whitespace-nowrap px-4 py-3 font-medium"><a href="{{ route('admin.loans.show', $l) }}" class="text-primary-700 hover:underline">{{ $l->loan_number }}</a></td>
                        <td class="px-4 py-3"><div class="flex items-center gap-2"><x-avatar :name="$l->member->full_name" :color="$l->member->avatar_color" size="xs" /><span class="text-[13px]">{{ $l->member->full_name }}</span></div></td>
                        <td class="px-4 py-3 text-[13px]">{{ $l->product->name }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ money($l->principal_amount) }}</td>
                        <td class="px-4 py-3"><div class="w-28"><x-progress :value="$l->total_amount ? $l->amount_paid / $l->total_amount * 100 : 0" :tone="$l->status==='overdue'?'danger':'primary'" showLabel /></div></td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums">{{ money($l->outstanding_balance) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-[13px] {{ $l->status === 'overdue' ? 'font-medium text-red-700' : 'text-neutral-600' }}">{{ $l->next_due_date ? fdate($l->next_due_date) : '—' }}</td>
                        <td class="px-4 py-3"><x-status :status="$l->status" :label="t('loans.status.'.$l->status)" /></td>
                    </tr>
                @empty<tr><td colspan="8"><x-empty :title="t('common.noData')" /></td></tr>@endforelse
            </tbody>
        </table>
        @if ($loans->hasPages())<div class="border-t border-neutral-100 px-4 py-3">{{ $loans->links() }}</div>@endif
    </x-card>

    @can('loans.apply')
        <x-modal name="loan" :title="t('loans.newApplication')">
            <form method="POST" action="{{ route('admin.loans.store') }}" class="grid gap-4" x-data="{ busy: false }" x-on:submit="busy = true">
                @csrf
                @if ($products->isEmpty())<p class="rounded-md bg-amber-50 px-3 py-2 text-[13px] text-amber-800">{{ t('loans.addProductFirst') }}</p>@endif
                <x-field :label="t('common.member')" name="member_id">
                    <x-member-select name="member_id" :selected="old('member_id')" :options="$members->map(fn ($m) => ['id' => $m->id, 'label' => $m->full_name.' — '.$m->member_number])" />
                </x-field>
                <x-field :label="t('loans.product')" name="loan_product_id">
                    <x-select name="loan_product_id" required>
                        @foreach ($products as $p)<option value="{{ $p->id }}" @selected(old('loan_product_id') === $p->id)>{{ $p->name }} ({{ money($p->minimum_amount) }} – {{ money($p->maximum_amount) }}, ≤ {{ $p->repayment_period }})</option>@endforeach
                    </x-select>
                </x-field>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field :label="t('common.amount')" name="amount"><x-input type="number" name="amount" min="1" step="1" required value="{{ old('amount') }}" /></x-field>
                    <x-field :label="t('loans.periodMonths')" name="period"><x-input type="number" name="period" min="1" step="1" required value="{{ old('period') }}" /></x-field>
                </div>
                <x-field :label="t('loans.rateThisLoan')" :hint="t('loans.rateBlank')" name="interest_rate">
                    <x-input type="number" name="interest_rate" min="0" max="100" step="0.01" inputmode="decimal" value="{{ old('interest_rate') }}" />
                </x-field>
                <x-field :label="t('loans.applicationDate')" name="application_date">
                    <x-input type="date" name="application_date" max="{{ now()->toDateString() }}" value="{{ old('application_date', now()->toDateString()) }}" />
                </x-field>
                <x-field :label="t('loans.purpose')" name="purpose"><x-input name="purpose" maxlength="255" required value="{{ old('purpose') }}" /></x-field>
                <button class="k-btn k-btn-primary" x-bind:disabled="busy">{{ t('common.submit') }}</button>
            </form>
        </x-modal>
    @endcan
</x-layouts.app>
