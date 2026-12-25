<?php

/*
 * The money pages of a schools console. Where a text here and one in
 * oversight.php have the same page, this one is for the schools panel and the
 * other for a health facility's.
 */
return [
    'body.owed|schools' => [
        'for' => __("A row for each school: what it is owed and for how long, what it owes, its staff pay, and the tax and social insurance it has not yet paid over. Shown only to people who may see the money."),
        'read' => [
            __("The figures are as they stood when each school sent the month. What is over 90 days old, and what is due for tax and social insurance, is marked in amber."),
            __("A school that does not send one of these figures says so in that column. It is not nought, and it is in no total."),
            __("“Of which fees for this school year” is the part still unpaid of the fees charged for the year, from the school's fee records. It is the figure the Overview adds up. “In all” comes from the school's books and can hold older fees and other debts."),
            __("Under each total is how many schools it adds up. A total from 6 of 40 is not the total of your schools."),
            __("A month sent before it ended, with nothing after it, is only part of that month. Its amounts are counted as they came, and a line in amber names it."),
            __("Schools that sent none of these figures are counted under the table; click “Which ones” for their names."),
        ],
        'do' => [
            __("Change the month at the top right."),
            __("Where it is offered, choose one part of your body or one type of school; the totals then cover those alone."),
            __("Click a school to open everything it sent for the month."),
            __("Print the page with the print button, or click “Download for Excel” if your role may. The workbook also gives what each school owes by age."),
        ],
        'words' => [
            __("Owed to the school") => __("Mostly fees not yet paid, from the school's books, by how long they have been owed."),
            __("Owed by the school") => __("Bills of suppliers and others the school has not yet paid."),
            __("Tax and social insurance not yet paid over") => __("Kept back from salaries, or due on them, and still to be paid to the State or the social insurance fund. Old amounts bring penalties."),
        ],
        'ask' => __("Which schools have the oldest debts, and which have taxes still to pay over?"),
    ],

    'body.budgets.compare|schools' => [
        'for' => __("Every school's budget for the year, side by side on its totals: what each planned and how far it has got. Shown only to people who may see the money."),
        'read' => [
            __("One card per school. Each bar is how much of a total is used; the upright mark on it is how much of its budget year has gone."),
            __("“ahead of the year” in red: spending more than 10 points past the year gone. “behind the year”: income more than 10 points short of it."),
            __("Planned for the year and So far give the surplus or deficit; a deficit is in red."),
            __("The table sets the totals side by side. Budget years can differ, so their totals may cover different twelve months."),
            __("“So far” counts the lines of each budget only. Where a school's daybook shows more or less for the same months, the page says so and by how much: most often it is money booked to no line. A budget sheet that explains the difference itself, with its loans and its bills paid later, is not named."),
            __("Those with no budget sheet for the month are counted at the top; click “Which ones” for the names. Either no budget covers the month in their system, or it has not arrived. They are left out of the total, which says so."),
            __("A month sent before it ended, with nothing after it, is only part of that month. Its amounts are counted as they came, and a line in amber names it."),
        ],
        'do' => [
            __("Change the month at the top right: “So far” runs from the start of each budget year to the end of that month."),
            __("Where it is offered, choose one part of your body or one type; the totals then cover those alone."),
            __("Click a name to open its budget sheet, line by line."),
            __("Print the page with the print button, or click “Download for Excel” if your role may."),
        ],
        'words' => [
            __("Year gone") => __("How much of that school's own budget year has passed by the end of the month."),
            __("Capital") => __("Spending on things that last, such as buildings and equipment, budgeted apart from day-to-day spending."),
        ],
        'ask' => __("Which budgets are being spent faster than the year is passing?"),
    ],

    'body.institutions.budget|schools' => [
        'for' => __("One school's own budget sheet for the year, line by line, against what has come in and gone out so far. Shown only to people who may see the money."),
        'read' => [
            __("Four figures: the budget year and its dates, how much of the year has gone, how much of the spending budget is used, and how much budgeted income has arrived."),
            __("Spending used more than 10 points ahead of the year gone shows in red."),
            __("Each line: budget, this month, so far, what is left (or still to come for income) and the share used. A heading includes the lines under it."),
            __("A line shaded red is “over budget”, or “spent with no budget”."),
            __("If nothing is budgeted yet, spending can be seen but not measured against a plan."),
            __("The sheet is set against the school's daybook for the same months. If the daybook shows more or less than the lines add up to, a note says by how much: most often it is money booked to no line."),
            __("Some schools also send rows under “Why the daybook shows other amounts”: loans and transfers, bills and salaries paid later than they are counted, and entries the accounts hold in another month. When these explain the whole difference, no note is shown."),
        ],
        'do' => [
            __("Change the month at the top right; only months with a budget sheet can be picked."),
            __("Click “Download for Excel” for a workbook: the budget lines part by part with budget, this month, so far, left and the share used, over-budget lines marked in red."),
            __("Print the sheet with the print button."),
        ],
        'words' => [
            __("Year gone") => __("How much of this budget year has passed by the end of the month chosen."),
            __("Capital") => __("Spending on things that last, such as buildings and equipment, budgeted apart from day-to-day spending."),
        ],
        'ask' => __("Which budget lines are over or spent with no budget?"),
    ],

    'body.institutions.versions|schools' => [
        'for' => __("What changed in a month a school sent more than once: two of its versions, figure by figure. Shown only to people who may see the money."),
        'read' => [
            __("The box at the top says how many figures changed, and whether one of the two versions is the one in use."),
            __("A changed figure is shaded and gives the change. “same” means it did not change; “sent now” and “no longer sent” mean only one of the versions carries it."),
            __("The page opens with the version in use against the last one whose figures were different."),
            __("Some systems count what is owed on the day the report is made; there it can change though nothing in the month did."),
        ],
        'do' => [
            __("Choose two versions and click Compare."),
            __("Open either version in full from the links at the foot."),
            __("Print the page with the print button before you ring the school."),
        ],
        'words' => [
            __("Version") => __("Each time a school's figures for a month change, its system sends the month again. Every version is kept; the last one is in use."),
        ],
        'ask' => __("What changed in this month, and what should I ask the school?"),
    ],

    'body.institutions.daybook|schools' => [
        'for' => __("The money in and out one school recorded in a month, line by line. Shown only to roles that may read daybooks and see the money."),
        'read' => [
            __("Four figures at the top: money in, money out, in less out (red if more went out), and the number of entries. They follow your search and filters, so they add up only the lines shown."),
            __("“Does the daybook agree with the monthly report?” sets money in less money out against the change in cash the school reported for the month. When they differ it gives the difference, the day each was sent, and what to ask the school: to send the older one again, or what is missing from the daybook."),
            __("Each line gives the date, reference, description, budget line, how it was paid, and the amount in or out."),
            __("A payment that was reversed is a line of its own the other way. Compare schools takes it off what it reversed."),
            __("This page names people, so every opening is recorded in Activity."),
            __("If it says nothing was sent, that does not mean no money moved; nothing has arrived here yet."),
        ],
        'do' => [
            __("Search for a name, a reference or a description; choose money in or out, the type, or how it was paid; then click Show. Clear removes them."),
            __("Change the month at the top right; only months it has sent can be picked."),
            __("Click “Download for Excel” for a workbook: a first sheet with the month's totals and how to read them, then every line with money in and money out in two columns, totals at the foot."),
            __("Print the page with the print button."),
        ],
        'words' => [
            __("Budget line") => __("The heading of its own budget the entry was booked to."),
            __("Other") => __("Money that is neither income nor spending, such as a loan or a move between two accounts. A supplier's bill can also come as Other."),
            __("Version") => __("If the month was corrected after it was first sent, the note at the foot says so; earlier versions are kept."),
        ],
        'ask' => __("What were the largest payments out this month, and to whom?"),
    ],

    'body.daybook.compare|schools' => [
        'for' => __("The daybooks of all your schools side by side over several months, so you can see how each one earns and spends. Shown only to people who may see the money."),
        'read' => [
            __("Built from every line in each daybook, but no person is named. Schools differ in size, so the percentages compare better than the totals."),
            __("Check “Months sent” first: in amber when a school has not sent every month, so its totals cover less time."),
            __("A month sent before it ended, with nothing after it, is only part of that month. Its amounts are counted as they came, and a line in amber names it."),
            __("The last row adds the schools up and says how many of them it covers. One that sent no daybook is not in it."),
            __("Side by side gives money in and out, fees, staff pay and other spending. A reversed payment or cancelled receipt is taken off what it corrected."),
            __("Staff pay adds what went through payroll and what was recorded under a heading that names salaries, and gives both parts when there are two."),
            __("Money that is neither income nor spending (loans, moves between accounts, opening balances) is in a table of its own and in no percentage."),
            __("What each spends most on uses its own headings, so names can differ. Month by month shows money in on top and money out under it, or “not sent”."),
        ],
        'do' => [
            __("Choose the months at the top right: last 6 months to begin with, or another choice, or months of your own (up to 36)."),
            __("Where it is offered, choose one part of your body or one type of school; every figure then covers those alone."),
            __("Under One heading, pick a heading as the schools name it, a subvention for example, to see it by school and month."),
            __("Click a school to read its daybook line by line, if your role may read daybooks."),
            __("Print the page with the print button, or click “Download for Excel” for the same tables in a workbook."),
        ],
        'words' => [
            __("Money in taken as cash") => __("The share of money received as physical cash, counting only lines whose method of payment was recorded."),
            __("Not through payroll") => __("Nothing in the daybook shows what the staff were paid, so their pay is counted in other spending."),
        ],
        'ask' => __("Which school spends the largest share on staff pay, and is that unusual?"),
    ],
];
