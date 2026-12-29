@extends('layouts.console')

@section('title', __('How this console works'))
@section('subtitle', $body?->name)

{{--
    The guide of a business body: an owner following his branches. Short, and
    about the owner's own pages only. Each page is described only if this
    person can open it. Nothing here speaks of schools or of health.
--}}

@php
    $user = auth()->user();
    $money = $user->can('finance.view');
    $branches = $user->can('institution.view');
    $warehouses = $service->warehouses()->count();
    $orders = $service->mayOrder($user);
    // Who runs the warehouse reads of it, and of the branches only what their right shows them.
    $w = $service->owner()?->warehousesFor($user)->first();
    $costs = $w && $user->can('warehouse.costs');
    $at = fn (string $page) => $w ? route('body.warehouse.'.$page, $w) : '';

    $pages = array_values(array_filter([
        [__('Overview'), route('body.dashboard'), $money
            ? __('Where you land. Each branch today, side by side: its sales and profit, the cash in its tills, what customers owe, and what it owes. Then what to look into, the advice on stock and the goods on their way.')
            : __('Where you land. Each branch today, side by side, then what to look into, the advice on stock and the goods on their way.'), $branches],
        [__('Sales and profit'), route('body.business.sales'), __('Sales and profit in large charts, over 7 days to a year: each branch, what sells, who sells, and how customers paid. The button Present shows them full screen, one at a time.'), $branches && $money],
        [__('Stock across the branches'), route('body.business.stock'), __('Every product, with what each branch holds and has sold. At the top, what to do: move goods from one branch to another, what to order, what has stopped selling, and what is not sold at the same price everywhere.')
            .($warehouses ? ' '.__('The warehouse is there too: goods are advised from it first.') : ''), $branches],
        [__('Goods between branches'), route('body.business.moves'), __('What one branch asked of another or sent to it, step by step, and what is waiting too long or arrived short.'), $branches],
        [__('Send goods'), $orders ? route('body.business.order') : '', __('Order goods to be sent to a branch. The staff of the place that holds them read the order in their own system, and send them or refuse.'), $orders],
        [__('To look into'), route('body.business.checks'), __('What the figures of the last 30 days say needs a question: a till that was short, a sale below cost, many cancelled sales, a branch that has gone silent.'), $branches],
        [__('All branches'), route('body.institutions.index'), __('The list of your branches, and whether each one is still sending. Open one for its own page. Where a branch keeps accounts, its months, its daybook and its staff list are there, to read or to download as an Excel file.'), $branches],
        [__('The warehouse'), $at('home'), __('What waits for its people, what it holds, what is on the way to the branches, and what happened last.'), (bool) $w],
        [__('Products and stock'), $at('products'), __('The product list of the warehouse, how many are held of each, and which product of each branch is which.'), (bool) $w],
        [__('Deliveries'), $at('moves'), __('Goods asked for, ordered, sent, received and sent back. Each delivery has a number and a paper to print for the driver.'), (bool) $w],
        [__('Purchases'), $at('purchases'), $costs ? __('What the warehouse bought, what was paid, and what is still owed.') : __('What the warehouse bought.'), $w && ($costs || $user->can('warehouse.purchase'))],
        [__('Suppliers'), $at('suppliers'), __('Whom the warehouse buys from, what is owed to each, and the payments.'), $costs],
        [__('Counts and losses'), $at('counts'), __('Counting what is really there, alone or with others, and writing off what is broken or gone.'), (bool) $w],
        [__('People'), route('body.manage.users.index'), __('Who can sign in to this console, and what each person may see and do.'), $user->can('user.view')],
        [__('Activity'), route('body.activity'), __('Who did what in this console, newest first: each sign-in, page opened, download and change.'), $user->can('audit.view')],
    ], fn ($page) => $page[3]));

    $round = array_values(array_filter([
        [__('What waits in the warehouse?'), __('Open The warehouse. Answer what the branches ask for, receive what they sent back, and ask about deliveries that take too long.'), $w && ! $branches],
        [__('What should be sent?'), __('The same page says which branch is running out of something the warehouse holds. Click it to prepare the delivery.'), $w && ! $branches && $user->can('warehouse.send')],
        [__('What should be bought again?'), __('Under To buy again are the products at or below their alert level.'), $w && ! $branches],
        [__('Has every branch been heard from?'), __('On the Overview each branch has a card that says when its figures were taken. Green: heard from in the last two hours. Amber: quiet for longer than that. Grey: it may not be open yet. Call it if it should be open.'), $branches],
        [__('How is the day going?'), __('Compare the sales with the same day last week and with the usual for that day of the week. Before closing time a lower figure is normal: a whole day is compared with the hours so far.'), $money],
        [__('What should be moved or ordered?'), $orders
            ? __('Open Stock across the branches and read What to do. “Order it” beside an advice orders the goods; or tell the branch manager, who can ask for them or send them from the branch\'s own system.')
            : __('Open Stock across the branches and read What to do. Then tell the branch manager: the goods are asked for or sent from the branch\'s own system.'), $branches],
        [__('Are goods waiting between two branches?'), __('Open Goods between branches. If a request has no answer, or goods sent have not been received, call the branch whose turn it is.'), $branches],
        [__('Does something wait in the warehouse?'), __('Its card on the Overview says so. Open it to see what was asked, what is on the way, and what is owed to suppliers.'), $w && $branches],
        [__('What needs a question?'), __('Open To look into, most serious first, and ask the branch manager about each line. A line is a question, not proof of anything.'), $branches],
    ], fn ($step) => $step[2]));

    $words = array_values(array_filter([
        [__('As of 14:20'), __('The time at which the branch took its figures. What was sold since then is not in them yet.'), $branches],
        [__('Profit'), __('Sales, less what customers brought back, less what the goods sold cost the branch. Rent, pay and other expenses are not taken off.'), $money],
        [__('The usual'), __('The average of the same day of the week over the four weeks before.'), $money],
        [__('Warehouse'), __('It buys and sends goods to the branches, and sells nothing. It is compared with none of them.'), $warehouses > 0],
        [__('Delivery note'), __('The paper that goes with the driver. With its number a branch without Internet can receive the goods.'), (bool) $w],
        [__('Asleep'), __('Goods held of which nothing was sold in 90 days.'), $branches],
        [__('Alert level'), __('The quantity at which a branch wants to order again. The branch sets it in its own system.'), $branches],
        [__('Arrived short'), __('The branch received fewer goods than the other one sent.'), $branches],
        [__('Not heard from today'), __('The branch has sent nothing since the day began. Its sales of today are not known, which is not the same as no sale.'), $branches],
        [__('Silent'), __('Nothing has been heard for two hours between 10:00 and 19:00, Monday to Saturday. The Internet may be down, or the shop closed.'), $branches],
        [__('A dash'), __('The branch did not send this figure. It does not mean zero.'), true],
    ], fn ($word) => $word[2]));
@endphp

@section('content')
<div class="max-w-4xl space-y-10">

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('What this console is') }}</h2>
        <div class="mt-3 space-y-3 text-[15px] leading-relaxed text-ink-soft">
            <p>{{ trans_choice(
                '{0}Each of your branches will keep its sales, its stock and its accounts in its own system.|{1}Your branch keeps its sales, its stock and its accounts in its own system.|[2,*]Each of your :count branches keeps its sales, its stock and its accounts in its own system.',
                $branchCount, ['count' => $branchCount]
            ) }} {{ __('Through the day, that system tells this console how the branch is doing. It does so by itself: nobody types anything in here. Without Internet the figures wait at the branch, and arrive when it returns.') }}@if ($warehouses) {{ __('A warehouse is different: it has no system of its own. Its people work in this console, and enter here what is bought, sent, counted and lost.') }}@endif</p>
            <p>{{ __('Here you can see your branches side by side, know what to move or to order, and see what is worth a question.') }}</p>
            <p class="rounded border-l-4 border-accent bg-surface px-4 py-3 text-ink">{{ __('This console never changes a branch\'s stock or its accounts, and never moves money. When a figure here looks wrong, check it in the branch\'s own system.') }}</p>
        </div>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('Your round') }}</h2>
        <p class="mt-2 text-[15px] text-ink-soft">{{ __('Five minutes, once a day.') }}</p>
        <ol class="mt-4 space-y-4">
            @foreach ($round as $i => [$title, $text])
                <li class="flex gap-4">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-accent text-sm font-semibold text-white">{{ $i + 1 }}</span>
                    <div>
                        <p class="font-medium text-ink">{{ $title }}</p>
                        <p class="mt-0.5 text-[15px] text-ink-soft">{{ $text }}</p>
                    </div>
                </li>
            @endforeach
        </ol>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('What each page is for') }}</h2>
        <dl class="mt-4 divide-y divide-rule rounded border border-rule bg-surface">
            @foreach ($pages as [$name, $href, $text])
                <div class="grid gap-1 px-4 py-3 sm:grid-cols-[12rem_1fr] sm:gap-4">
                    <dt><a href="{{ $href }}" class="font-medium text-ink underline underline-offset-2 hover:text-ink-soft">{{ $name }}</a></dt>
                    <dd class="text-sm text-ink-soft">{{ $text }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-3 text-sm text-ink-soft">{{ __('To keep or share a page, use Print: your browser can also save it as a PDF file.') }}</p>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('Words you will see') }}</h2>
        <dl class="mt-4 divide-y divide-rule rounded border border-rule bg-surface">
            @foreach ($words as [$word, $meaning])
                <div class="grid gap-1 px-4 py-3 sm:grid-cols-[12rem_1fr] sm:gap-4">
                    <dt class="font-medium text-ink">{{ $word }}</dt>
                    <dd class="text-sm text-ink-soft">{{ $meaning }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('When something looks wrong') }}</h2>
        <div class="mt-3 space-y-3 text-[15px] leading-relaxed text-ink-soft">
            <p>{{ __('Ask the branch manager first. Most things have an ordinary explanation; the point is to know it.') }}</p>
            <p>{{ __('If a branch is open and still nothing arrives, or this console itself seems wrong, tell the people who run this console. They can see whether the branch\'s system is still connected.') }}</p>
        </div>
    </section>
</div>
@endsection
