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

    'body.institutions.versions|schools' => [
        'for' => __("What changed in a month a school sent more than once: two of its versions, figure by figure. Shown only to people who may see the money."),
        'read' => [
            __("The box at the top says how many figures changed, and whether one of the two versions is the one in use."),
            __("A changed figure is shaded and gives the change. “same” means it did not change; “sent now” and “no longer sent” mean only one of the versions carries it."),
            __("The page opens with the version in use against the last one whose figures were different."),
            __("What is owed is counted on the day a report is made, so it can change though nothing in the month did."),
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
            __("“Does the daybook agree with the monthly report?” sets money in less money out against the change in cash the school reported for the month. When they differ it gives the difference and what a daybook often leaves out."),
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
