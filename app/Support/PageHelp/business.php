<?php

// Help for a business body's pages (App\Support\PageHelp): an owner following his branches.
return [

    'body.dashboard|business' => [
        'for' => __('Your first stop: how each branch is doing today, side by side, from what its till sent last, with what to look into, what to do with the stock and the goods on their way.'),
        'read' => [
            __('Each branch has its own card. "as of 14:20" is when its figures were taken; green means it was heard from in the last two hours, amber that it has gone quiet.'),
            __('Sales today against the same day last week and against the usual for that weekday (the four weeks before). Until the day is over, a lower figure is normal.'),
            __('Under the line: money received today, sold on credit, cash in the tills, what customers owe (in red what is over 60 days), what is owed to suppliers, deposits held, orders open, deliveries and stock held at cost.'),
            __('This month so far is compared with the same days last month. The strip under the cards adds the branches up.'),
        ],
        'do' => [
            __('The page refreshes itself every minute: a sale rung up at a till shows here within a few minutes.'),
            __('Sales and profit opens the charts, ready to present. Stock across the branches gives the advice in full.'),
            __('Click All beside a block to open the whole list.'),
        ],
        'words' => [
            __('Profit') => __('Sales less returns less what the goods sold cost the branch.'),
            __('The usual') => __('The average of the same weekday over the four weeks before.'),
            __('Cash in the tills') => __('What the open and last-closed tills hold, as the branch last said.'),
        ],
        'ask' => __('Which branch is doing better today, and why?'),
    ],

    'body.business.sales' => [
        'for' => __('The branches\' sales and profit in a few large charts, over 7 days to a year: ready to show in a meeting.'),
        'read' => [
            __('At a glance gives the totals, then one line per branch: margin is profit over sales; the average sale is sales over the number of sales.'),
            __('Day by day draws each branch\'s own line; over six months or a year it goes week by week.'),
            __('What sells ranks the categories; who sells ranks the sellers by name with their branch and share of sales.'),
            __('How customers paid counts everything handed over, old debts and order deposits included.'),
        ],
        'do' => [
            __('Pick the span at the top right: 7 days, 30 days, 90 days, six months or a year.'),
            __('Present (or the P key) shows one chart at a time, full screen. Arrows move between them; Esc ends.'),
            __('Hover a chart for the figures; click a name in its legend to hide or show that branch.'),
        ],
        'words' => [
            __('Margin') => __('Profit as a share of sales.'),
            __('On credit') => __('Sold and not yet paid for.'),
        ],
        'ask' => __('Which categories make the most profit, and in which branch?'),
    ],

    'body.business.stock' => [
        'for' => __('Every product across the branches, one line each, with what to do: move, order, asleep, price.'),
        'read' => [
            __('Each branch column gives what it holds and what it sold in 30 days. Red means it sells and has reached its alert level.'),
            __('Move: a branch holds what it does not sell, another sells it and has little left. Order: it sells and no branch can spare any.'),
            __('Asleep: held and nothing sold in 90 days, with the money tied up. Price: the same product is not sold at the same price everywhere.'),
            __('Products are matched by their code, the same in every branch. A product whose code could not be used is counted as left out.'),
        ],
        'do' => [
            __('Find a product by name, code or category.'),
            __('Tell the branch manager to ask for or send the goods from their till: the move then shows under Goods between branches.'),
            __('Stop sharing hides each branch\'s quantities from the others\' tills; Share again brings them back.'),
        ],
        'words' => [
            __('Alert level') => __('The quantity at which the branch wants to reorder.'),
            __('Value at cost') => __('What the goods held cost the branch.'),
        ],
        'ask' => __('What should I move between the branches this week?'),
    ],

    'body.business.moves' => [
        'for' => __('Goods one branch asked of another, or sent to it, step by step, over the last 30 days.'),
        'read' => [
            __('Asked: one branch asked, the other has not answered. On the way: sent, not yet received. Received, refused or cancelled close it.'),
            __('Waiting too long: asked more than 2 days ago, or sent more than 5 days ago and not received.'),
            __('Arrived short: fewer received than sent, with the branch\'s note. Each branch records its own stock; the console only passes the steps on.'),
        ],
        'do' => [
            __('Call the branch whose step is waiting. A shortfall is a question to ask the driver and the two managers.'),
        ],
        'words' => [],
        'ask' => __('Which goods between branches are waiting, and since when?'),
    ],

    'body.business.checks' => [
        'for' => __('What the branches\' own figures say needs a look over the last 30 days, worked out by the console.'),
        'read' => [
            __('Act now: a till closed short, a sale below cost, goods that never arrived or arrived short, a branch silent in opening hours.'),
            __('Look into: many cancelled sales, big discounts, stock written off, late deliveries, debts over 60 days.'),
            __('Keep an eye: a day well below the usual for that weekday, a request unanswered.'),
        ],
        'do' => [
            __('Ask the branch manager about each line: these are questions, not proof of anything.'),
        ],
        'words' => [
            __('Silent') => __('Nothing heard for two hours between 10:00 and 19:00, Monday to Saturday, in the branch\'s own time.'),
        ],
        'ask' => __('What should I ask each branch manager about this week?'),
    ],
];
