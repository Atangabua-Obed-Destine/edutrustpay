@props([
    'goods' => [],          // [{id, sku, name, sub?, find?, rank?, limit?, price?, known?, hidden?, values?: {box: '…'}}]
    'columns' => [],        // [{key, label, kind: qty|money|text|select, required?, placeholder?, options?: [[value, text]]}]; the first is the quantity
    'lines' => [],          // [{id, values: {}, pick?, as_new?}]: what the page starts with
    'max' => 200,
    'fixed' => false,       // the lines are given: counted or answered, none added and none taken out
    'total' => null,        // {qty: 'qty', each: 'cost', words: 'Total :n FCFA'}
    'match' => null,        // {items: [{id, sku, name, sub?, taken?}], near: {goods id: [item id]}, may: bool, words: {which, is, find, may_not, choose, fresh?, make_new?}}
    'create' => null,       // {url, nearest, units?: [...]}: a product not in the list yet, without leaving the form
    'draft' => null,        // names the form, to keep what is typed in this browser; null keeps nothing
    'empty' => null,        // said while nothing is chosen
    'mayBeEmpty' => false,
    'label' => null,        // over the search box
])
{{--
    The goods of a warehouse form, inside a <form> that has a hidden `id` (its
    uuid). resources/js/goods.js draws it. The lines arrive as one JSON field:
    lines = [{product|line, …boxes, pick?, as_new?}], with count = how many;
    App\Support\TypedLines reads them, and a form that comes back starts from
    what was typed.
--}}
@php
    $back = \App\Support\TypedLines::old();
    $words = [
        'none_found' => __('No product matches.'), 'none_at_all' => __('There is no product to choose.'),
        'more' => __('and :n more: write a little more of the name'), 'full' => __('At most :max products on one form. Send the others on a second one.'),
        'remove' => __('Take out :name'), 'change' => __('Change'), 'gone' => __('Not in the list any more. Take it out.'),
        'not_a_number' => __('“:value” is not a number.'), 'over' => __('More than there is (:n)'),
        'fill' => __(':name: fill in “:what”.'), 'empty' => __('Add at least one product.'),
        'offline' => __('No connection. Send it when the connection is back.'),
        'offline_kept' => __('No connection. What you typed is kept in this browser: send it when the connection is back.'),
        'draft' => __('What you had typed on :when was kept, and is here again.'),
        'is_it' => __('Is it one of these?'), 'signed_out' => __('You were signed out meanwhile. Sign in again in another tab, then press the button again.'),
        'no_answer' => __('No answer from the console. Check the connection and try again.'),
    ];
    $config = [
        'goods' => array_values($goods), 'columns' => array_values($columns), 'lines' => $back ?? array_values($lines), 'returned' => $back !== null,
        'max' => $max, 'fixed' => $fixed, 'total' => $total, 'match' => $match, 'create' => $create, 'draft' => $draft, 'user' => auth()->id(),
        'may_be_empty' => $mayBeEmpty, 'words' => $words,
    ];
    $box = 'mt-1 w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent';
@endphp
<div data-goods-form>
    @if ($errors->has('lines') || $errors->has('lines.*'))
        <ul class="mb-3 space-y-1 rounded border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">
            @foreach (collect($errors->get('lines'))->concat(collect($errors->get('lines.*'))->flatten())->unique() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif
    <noscript><p class="mb-3 text-sm text-rose-700">{{ __('Choosing the goods needs JavaScript, which is switched off in this browser.') }}</p></noscript>
    <div data-goods-draft hidden class="mb-3 rounded-xl bg-sky-50 px-4 py-3 text-sm text-sky-900 ring-1 ring-sky-200">
        <span data-words></span>
        <button type="button" class="ml-2 font-semibold underline">{{ __('Start again') }}</button>
    </div>
    <p data-goods-problem class="mb-2 text-sm font-semibold text-rose-700" role="alert"></p>

    <ul data-goods-lines class="divide-y divide-rule"></ul>
    @unless ($fixed)
        <p data-goods-none class="text-sm text-ink-muted">{{ $empty ?? __('Nothing chosen yet. Find a product below and click it.') }}</p>
    @endunless
    @if ($total)
        <p data-goods-total class="border-t border-rule pt-3 text-right text-[17px] font-bold tabular-nums text-ink" aria-live="polite"></p>
    @endif

    @unless ($fixed)
        <div class="mt-4 border-t border-rule pt-4">
            <label class="block text-sm font-medium text-ink-soft">{{ $label ?? __('Find a product') }}
                <input type="search" data-goods-search autocomplete="off" placeholder="{{ __('Name, code or category; or scan the code') }}" class="{{ $box }}">
            </label>
            <p data-goods-said class="mt-1 text-sm text-ink-muted" aria-live="polite"></p>
            <ul data-goods-found class="mt-2 divide-y divide-rule" aria-live="polite"></ul>
        </div>
        @if ($create)
            <div data-goods-new class="mt-3">
                <button type="button" data-open class="text-sm font-semibold text-accent hover:underline">{{ __('Not in the list? Add a product') }}</button>
                <div data-box hidden class="mt-3 rounded-xl bg-surface-sunk p-4">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm text-ink-soft">{{ __('Name') }}<input type="text" data-field="name" data-name maxlength="200" autocomplete="off" class="{{ $box }}"></label>
                        <label class="block text-sm text-ink-soft">{{ __('Code (left empty, one is made)') }}<input type="text" data-field="sku" maxlength="60" autocomplete="off" class="{{ $box }}"></label>
                        <label class="block text-sm text-ink-soft">{{ __('Unit') }}<input type="text" data-field="unit" maxlength="60" autocomplete="off" placeholder="{{ __('Pieces, boxes, metres…') }}" class="{{ $box }}"></label>
                        <label class="block text-sm text-ink-soft">{{ __('Selling price in the branches') }}<input type="text" data-field="price" maxlength="20" inputmode="decimal" autocomplete="off" class="{{ $box }}"></label>
                    </div>
                    <div data-near class="mt-3" aria-live="polite"></div>
                    <p data-wrong class="mt-2 text-sm font-semibold text-rose-700" role="alert"></p>
                    <button type="button" data-save class="mt-3 rounded-lg bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Add it to the list') }}</button>
                </div>
            </div>
        @endif
    @endunless

    <input type="hidden" name="lines" data-goods-field value="[]">
    <input type="hidden" name="count" data-goods-count value="0">
    <script type="application/json" data-goods-config>{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) !!}</script>
</div>
