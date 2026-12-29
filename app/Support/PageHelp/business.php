<?php

// Help for a business body's pages (App\Support\PageHelp): an owner following his branches.
// ['warehouse', …] is read by an owner who has one, ['order', …] by who may order goods to be sent.
return [

    'body.dashboard|business' => [
        'for' => __('Your first stop: how each branch is doing today, side by side, from what its till sent last, with what to look into, what to do with the stock and the goods on their way.'),
        'read' => [
            __('Each branch has its own card. "as of 14:20" is when its figures were taken; green means it was heard from in the last two hours, amber that it has gone quiet, grey that it may not be open yet.'),
            __('Sales today against the same day last week and against the usual for that weekday (the four weeks before). Until the day is over, a lower figure is normal.'),
            __('Under the line: money received today, sold on credit, cash in the tills, what customers owe (in red what is over 60 days), what is owed to suppliers, deposits held, orders open, deliveries and stock held at cost.'),
            __('This month so far is compared with the same days last month, when the branch sent every one of those days. A branch that began later says so and is not compared. The strip under the cards adds the branches up.'),
            __('“3 days in between not sent” means days are missing between others that came. The branch manager opens “Owner\'s console” in the branch\'s own system and clicks “Send now”: the last 31 days are then sent again. If days stay missing, tell the people who run this console.'),
            __('“nothing sent yet” means the branch has never sent its sales: they are not known, which is not the same as no sale. A total then says how many branches it covers.'),
            ['warehouse', __('The warehouse has a card of its own after the branches, and is compared with none of them: what it holds, what it still has to answer, what it sent that has not been received, and what arrived short in the last 30 days.')],
            ['warehouse', __('If you may see the money: “All your stock, at cost” counts each product once, in the branches, in the warehouse or on the road between them.')],
            __('“not heard from today” means the branch has sent nothing since the day began: its sales are not known, and no total counts them. The Internet may be down there, or the shop closed. In the morning and on a Sunday, a branch that was still in touch the evening before says “not heard from yet today”: it may not be open yet. On a Monday, in touch on Saturday or Sunday is enough.'),
        ],
        'do' => [
            __('The page refreshes itself every minute: a sale rung up at a till shows here within a few minutes.'),
            __('Sales and profit opens the charts, ready to present. Stock across the branches gives the advice in full.'),
            __('Click All beside a block to open the whole list.'),
            ['order', __('“Order it” beside an advice opens the order with the product and the quantity filled in.')],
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
            ['warehouse', __('A warehouse sells nothing and is not here. A branch that became a warehouse is left out too, with what it sold before; a line under the first table says so.')],
            __('A day or a month a branch did not send is left empty in the charts: its sales are not known. A day it sent with no sale shows at zero. “first day sent: 25 November” means the totals of that branch begin on that day.'),
            __('“3 days in between not sent” means days are missing between others that came. The branch manager opens “Owner\'s console” in the branch\'s own system and clicks “Send now”: the last 31 days are then sent again. If days stay missing, tell the people who run this console.'),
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
            ['warehouse', __('The warehouse has its own column: what it holds, and what of it is promised. Goods are advised from the warehouse first, then from a branch that can spare them.')],
            ['warehouse', __('“promised” is asked for or ordered and not sent yet. “on the way” is asked for, ordered or sent, and not yet in the stock list of the branch.')],
            __('Asleep: held and nothing sold in 90 days, with the money tied up. Price: the same product is not sold at the same price everywhere.'),
            __('Products are matched by their code, the same in every branch. A product whose code could not be used is counted as left out.'),
        ],
        'do' => [
            __('Find a product by name, code or category.'),
            ['no order', __('Tell the branch manager to ask for or send the goods from their till: the move then shows under Goods between branches.')],
            ['order', __('Click “Order it” beside an advice, or “Send goods” at the top, to order the goods yourself. Or tell the branch manager to ask for them from their till. Either way the move shows under Goods between branches.')],
            __('Stop sharing hides each branch\'s quantities from the others\' tills; Share again brings them back.'),
            ['warehouse', __('Stop sharing also stops the warehouse from reading what the branches hold and sell.')],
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
            ['order', __('“ordered here by” is an order given in this console. Where less was sent than ordered, the product says how many of how many.')],
        ],
        'do' => [
            ['order', __('“Send goods” gives the order to send goods to a branch. “Withdraw the order” takes it back, as long as it has not been answered.')],
            __('Call the branch whose step is waiting. A shortfall is a question to ask the driver and the two managers.'),
        ],
        'words' => [],
        'ask' => __('Which goods between branches are waiting, and since when?'),
    ],

    'body.business.order' => [
        'for' => __('Order goods to be sent from one place to a branch. The staff there read the order in their own system, and send the goods or refuse.'),
        'read' => [
            __('“not promised” is what the place holds, less what it has already been asked or ordered to send. An order cannot be for more.'),
            __('Beside each product is how the branch stands for it: what it has, what it sold in 30 days, and what is already on the way.'),
            __('The figures are those of the last stock list of the place. Its date is under From.'),
        ],
        'do' => [
            __('Choose From and To, then find each product by name, code or category, click it and write how many.'),
            __('“Add them” puts in at once everything this console advises for that branch.'),
            __('Click “Give the order”. No stock changes yet: that happens when the staff send the goods, and again when the branch receives them.'),
            __('Follow it under Goods between branches. Until it is answered you can withdraw it there.'),
        ],
        'words' => [
            __('Refused') => __('The place does not send the goods. Its note says why, when it left one.'),
        ],
        'ask' => __('What should I send to the branches this week?'),
    ],

    'body.business.checks' => [
        'for' => __('What the branches\' own figures say needs a look over the last 30 days, worked out by the console.'),
        'read' => [
            __('Act now: a till closed short, a sale below cost, goods that never arrived or arrived short, a branch silent in opening hours.'),
            __('Look into: many cancelled sales, big discounts, stock written off, late deliveries, debts over 60 days.'),
            __('Keep an eye: a day well below the usual for that weekday, a request unanswered.'),
            ['warehouse', __('A warehouse is looked at too, but not for its sales: it has none. If it does sell, that is a line here, because it should not.')],
        ],
        'do' => [
            __('Ask the branch manager about each line: these are questions, not proof of anything.'),
            __('For one branch alone, open its own page from All branches and click its line about things to look into.'),
        ],
        'words' => [
            __('Silent') => __('Nothing heard for two hours between 10:00 and 19:00, Monday to Saturday, in the branch\'s own time.'),
        ],
        'ask' => __('What should I ask each branch manager about this week?'),
    ],

    'body.guide|business' => [
        'for' => __('How this console works: what it is, your daily round, what each page is for, and the words it uses. Come back when a word elsewhere is unclear.'),
        'read' => [
            __('What this console is: each branch\'s system tells it how the branch is doing, by itself. The console never changes anything in a branch\'s own system.'),
            __('What each page is for lists only the pages you may open. Click a name to go there.'),
        ],
        'do' => [
            __('Follow the round once a day: is every branch heard from, how is the day going, what to move or order, what to ask.'),
            __('When something looks wrong, ask the branch manager. If a branch has stopped sending, tell the people who run this console.'),
        ],
        'words' => [],
        'ask' => __('What should I look at first today?'),
    ],

    'body.institutions.index|business' => [
        'for' => __('The list of your branches, and whether each one is still sending. Open one for its own page.'),
        'read' => [
            __('Sending: whether the branch has been in touch lately. A branch that is silent tells you nothing, so call it.'),
            __('Latest month: the last month of accounts it has sent. A branch that keeps no accounts sends none, and its sales and stock arrive all the same.'),
        ],
        'do' => [
            __('Click a name to open the branch\'s page.'),
            __('Click “Set up” for its connection, its keys and what remains to be done, if your role may.'),
        ],
        'words' => [
            __('Switched off') => __('A branch that is no longer expected to send. It stays in the list with its history.'),
        ],
        'ask' => __('Which branch has not been in touch, and since when?'),
    ],

    'body.manage.institutions.create|business' => [
        'for' => __('Add a branch or a warehouse to this console. Its system will then send its figures here by itself.'),
        'read' => [
            __('“Branch or warehouse”: a branch sells to customers. A warehouse only sends goods to the branches: it is compared with none of them, and its system may read how many of each product they hold and sell, never money.'),
            __('Its name must differ from every other branch\'s. Where two share a name, add the town.'),
            __('Contact: whom to ring when the branch goes silent.'),
            __('“Warn after how many days without a report”: leave it blank to use your own setting.'),
        ],
        'do' => [
            __('Fill in at least its name, its type and its system, then click “Add the branch”.'),
            __('Next, on its set-up page, issue a connection key and give it, with its reference, to whoever sets up its system.'),
        ],
        'words' => [],
        'ask' => __('What do I need before I add a branch?'),
    ],

    'body.manage.institutions.edit|business' => [
        'for' => __('Change a branch\'s details: its name, contact, year, warning days or whether it is active.'),
        'read' => [
            __('“Branch or warehouse”: a branch sells to customers. A warehouse only sends goods to the branches. A branch made a warehouse is left out of the sales from then on, with what it sold before; nothing is deleted, and it can be made a branch again.'),
            __('Its name must differ from every other branch\'s. Where two share a name, add the town.'),
            __('Contact: whom to ring when the branch goes silent.'),
            __('“Its year starts in” changes no figure, only which twelve months “The year so far” adds up.'),
        ],
        'do' => [
            __('Change what you need, then click Save changes.'),
            __('Untick “Active” only if it is no longer expected to send. Nothing it sent is deleted.'),
        ],
        'words' => [
            __('Active') => __('It is expected to send its figures, and you are warned when it goes silent.'),
        ],
        'ask' => __('What happens to a branch\'s figures if I switch it off?'),
    ],

    'body.manage.institutions.show|business' => [
        'for' => __('One branch\'s set-up: what its system sends, its connection keys, what remains to be done, and whether it is sending.'),
        'read' => [
            __('“What its system sends” ticks itself as the parts of its accounts arrive. A part not sent shows as “doesn\'t send this” on every page, never as zero.'),
            __('Connection keys: the key its system uses to send here. Without one it cannot send anything, which looks the same as a branch that has gone silent.'),
            __('“Getting started” is the list of what remains to be done. Some steps tick themselves; the others are ticked by hand.'),
            __('“Is it sending?” says when it last sent and when it was last in touch.'),
        ],
        'do' => [
            __('Click Edit to change its name, contact, year or warning days.'),
            __('Issue a key, then give the sheet shown to whoever sets up its system: the four values, and what to do after them. “Print this sheet” prints it alone. The secret is shown once only; copy it at once.'),
            __('When someone who held the key leaves: Replace it (the old key keeps working for 48 hours), or Revoke it now, giving a reason.'),
        ],
        'words' => [
            __('Connection key') => __('The key and secret its system signs its figures with, so the console knows they are genuine and whose they are.'),
            __('Check-in') => __('A short signal its system sends once a day to say it is still connected.'),
        ],
        'ask' => __('Why has this branch stopped sending, and what should I check?'),
    ],
];
