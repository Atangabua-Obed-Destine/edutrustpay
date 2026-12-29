<?php

// Help for the pages of an owner's warehouse, kept in this console (App\Support\PageHelp).
// ['costs', …] is read by who may see what goods cost.
return [

    'body.warehouse.create' => [
        'for' => __('Add a warehouse: a place where goods are bought, kept, and sent from to the branches. It is run here, in this console, and needs no other system.'),
        'read' => [__('A warehouse sells nothing. It is compared with no branch, and no sale is ever entered for it.')],
        'do' => [__('Give it a name and its town, then follow the four steps on its page: the product list, what is there today, which product is which at the branches, the first delivery.')],
        'words' => [],
        'ask' => __('How do I start with a warehouse?'),
    ],

    'body.warehouse.settings' => [
        'for' => __('The name of the warehouse, its town, and whom to call.'),
        'read' => [__('The name, the town and the phone are printed on every delivery note.')],
        'do' => [__('Change what you need, then save.')],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.home' => [
        'for' => __('The warehouse at a glance: what waits for you, what it holds, what is on the way, and what happened last.'),
        'read' => [
            __('What waits for you: goods asked for by a branch or ordered by the owner, goods sent back, and deliveries that take too long. Click a line to go to it.'),
            __('To buy again: products at or below the alert level written in the product list.'),
            __('“is running out of”: the branch sells a product, has little left, and the warehouse holds some.'),
            ['costs', __('Stock held is worth what the goods cost on average, not what they sell for.')],
        ],
        'do' => [
            __('Start with the first line of What waits for you.'),
            __('“Prepare a delivery” opens the delivery to that branch, with what it is running out of one click away.'),
        ],
        'words' => [
            __('On the way') => __('Sent from here, and not yet received by the branch. It is in the stock of neither.'),
        ],
        'ask' => __('What should I do first today?'),
    ],

    'body.warehouse.products' => [
        'for' => __('The product list of the warehouse, with how many are held of each.'),
        'read' => [
            __('One list serves every warehouse of the owner. Each branch keeps its own codes in its own system.'),
            ['costs', __('One costs: the average of what was paid for those held now.')],
        ],
        'do' => [
            __('Click a product for all that came in and went out of it.'),
            __('Bring in products takes them from a branch, so that nobody types them again.'),
            __('Match with the branches says which product of a branch is which of this list.'),
        ],
        'words' => [__('Alert level') => __('When this many or fewer are left, the home page says to buy again.')],
        'ask' => __('Which products should be bought again?'),
    ],

    'body.warehouse.products.show' => [
        'for' => __('One product: how many are held, what each branch calls it, and every change since the first day.'),
        'read' => [__('Each line says what happened, how many, and how many were left. A line is never changed: a mistake is put right by another line.')],
        'do' => [__('Click what happened to open the delivery, the purchase or the count it came from.')],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.products.import' => [
        'for' => __('Bring products of a branch into the list of the warehouse, each matched with the branch from the start.'),
        'read' => [__('Products come with their name, unit, category and selling price. Quantities do not: what the branch holds is not in the warehouse.')],
        'do' => [__('Tick what the warehouse deals in. Where the console finds that a product is in the list already, say whether it is the same one.')],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.matching' => [
        'for' => __('Every branch has its own codes. Here somebody says once which product of a branch is which of the warehouse, and it is remembered.'),
        'read' => [
            __('The console only suggests, by code and by name. Nothing is matched until a person confirms it.'),
            __('Waiting for your word: the branch booked a delivery on another product, or a matched product has another name now.'),
        ],
        'do' => [
            __('Confirm together those with the same code and name, after taking the tick off what is wrong.'),
            __('For the others click what it is, or write the warehouse\'s code. Leave empty what the warehouse does not deal in.'),
            __('Undo a wrong match in the list at the bottom. Goods already on the road keep the code they left with.'),
        ],
        'words' => [],
        'ask' => __('Which products are not matched yet?'),
    ],

    'body.warehouse.opening' => [
        'for' => __('What is in the warehouse on the day it starts here: each product, how many there are, and what one cost.'),
        'read' => [__('It is entered once for each product. Afterwards the stock changes by purchases, deliveries, counts and losses.')],
        'do' => [__('Count first, then enter. It can be done in several parts. A number typed wrong is corrected on the page of the entry, under Purchases or in the history of the product.')],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.purchases' => [
        'for' => __('What the warehouse bought, from whom, and what is still owed for it.'),
        'read' => [['costs', __('Owed is the total less what was paid. A date in red is past.')]],
        'do' => [__('Click a day to open the purchase, to put right what was typed wrong, or to cancel it.')],
        'words' => [],
        'ask' => __('What do we owe to suppliers, and what is late?'),
    ],

    'body.warehouse.purchases.create' => [
        'for' => __('Enter goods that were bought. They are in the stock as soon as the form is sent.'),
        'read' => [__('What you type is kept in this browser until it is sent: a lost connection costs nothing.')],
        'do' => [
            __('Find each product by name or code, or scan it. Write how many and what one cost.'),
            __('Say what was paid with it: nothing, all or a part. The rest is owed to the supplier.'),
        ],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.purchases.show' => [
        'for' => __('One purchase: its goods, what was paid, and every correction.'),
        'read' => [__('A correction changes the debt to the supplier too, and stays written under the line.')],
        'do' => [
            __('“It was typed wrong” puts the quantity or the cost right. What has already been sent to a branch cannot be taken back out by it.'),
            __('A purchase can be cancelled only while its goods are still here, and after its later payments are cancelled.'),
        ],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.suppliers' => [
        'for' => __('Whom the warehouse buys from, and what is owed to each. The largest debt is first.'),
        'read' => [__('Should have been paid: the day to pay, written on the purchase, is past.')],
        'do' => [__('Click a supplier to enter a payment or a debt from before.')],
        'words' => [],
        'ask' => __('Which supplier should be paid first?'),
    ],

    'body.warehouse.suppliers.show' => [
        'for' => __('One supplier: what was bought, what is owed, and what was paid.'),
        'read' => [__('One payment can cover several purchases. It pays the oldest first, unless you share it out yourself.')],
        'do' => [
            __('Enter a payment when the money was given. This console moves no money: it only writes it down.'),
            __('A payment entered by mistake is cancelled with a word why. The sum is then owed again.'),
        ],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.moves' => [
        'for' => __('Every delivery between the warehouse and the branches, both ways.'),
        'read' => [
            __('To answer: a branch asks for goods, or the owner ordered them. On the way: sent and not yet received. To receive: a branch sent goods back.'),
            __('Arrived short: the branch received fewer than were sent.'),
        ],
        'do' => [__('Find a delivery by the number on its paper, by branch or by product.')],
        'words' => [],
        'ask' => __('Which deliveries are waiting, and since when?'),
    ],

    'body.warehouse.moves.show' => [
        'for' => __('One delivery: its goods, where it stands, and what you can do with it now.'),
        'read' => [__('Each product shows the warehouse\'s code and the branch\'s own. The history at the bottom says who did what, and when.')],
        'do' => [
            __('Asked for: send all, fewer, or 0 to leave a product out; or send nothing and say why.'),
            __('On the way: print the delivery note. If the delivery does not happen, take it back only when all its goods are in the warehouse. If the branch received them after all, what the branch says counts.'),
            __('Arrived short: ask the driver and the branch. What came back with the van is entered here and goes into the stock again.'),
            __('Sent back by a branch: count what arrived, and say how many of them are broken.'),
        ],
        'words' => [],
        'ask' => __('What does it mean when a delivery arrives short?'),
    ],

    'body.warehouse.moves.note' => [
        'for' => __('The paper that goes with the driver. It has the branch\'s own codes, and no price.'),
        'read' => [__('The number at the top is the delivery\'s own. A branch without Internet can type it to receive the goods; its system finds the delivery later.')],
        'do' => [__('Print two: one stays with the branch, one comes back signed.')],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.send' => [
        'for' => __('Send goods to a branch, to one of its locations.'),
        'read' => [
            __('The goods leave the stock when you press the button. They enter the branch\'s stock when the branch receives them in its own system.'),
            __('Beside each product: how many are held here, how the branch stands for it, and what others have asked for.'),
        ],
        'do' => [
            __('Choose the location, or let the branch decide when the goods arrive.'),
            __('Where a product is not matched yet, say which product of the branch it is, or that it is new there. A new one needs a selling price, and at the branch somebody who may add products.'),
            __('Print the delivery note and give it to the driver.'),
        ],
        'words' => [],
        'ask' => __('What should I send to the branches this week?'),
    ],

    'body.warehouse.counts' => [
        'for' => __('Counting what is really there, and the counts of before.'),
        'read' => [__('A count may take an hour or several days, and several people can work on it together. Goods may be sent meanwhile.')],
        'do' => [__('Before you start, enter what was bought, and enter as sent what is already in a van.')],
        'words' => [],
        'ask' => __('How do I count the warehouse?'),
    ],

    'body.warehouse.counts.show' => [
        'for' => __('One count: write what you find, see the differences, then close it.'),
        'read' => [
            __('Each number is saved by itself as you type it. “saved” beside it says so.'),
            __('To count again: goods moved between the count and now, so nobody can say what is missing.'),
            __('What is left empty was not counted, and stays as the books have it. Write 0 when there is none.'),
        ],
        'do' => [__('Close the count when the differences look right. Only then are the books changed.')],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.losses.create' => [
        'for' => __('Take out of the stock what is broken, spoiled, stolen or gone.'),
        'read' => [__('A loss stays in the history with the reason, the note and the name of who entered it.')],
        'do' => [__('Find the product, write how many, choose why, and say what happened.')],
        'words' => [],
        'ask' => null,
    ],

    'body.warehouse.history' => [
        'for' => __('Every change of what the warehouse holds, the last first. Nothing in it is ever changed or deleted.'),
        'read' => [__('A quantity with a minus went out. “for :day” means it was entered later than it happened.', ['day' => '3 Dec'])],
        'do' => [__('Choose a kind, days or a product. Excel gives the same list as a file.')],
        'words' => [],
        'ask' => __('What was lost this month?'),
    ],
];
