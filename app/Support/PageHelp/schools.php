<?php

// Help for the pages a secretariat of schools shares with a health service (App\Support\PageHelp):
// the statistics, What schools send, and the guide. Plain words for an education secretary, a
// principal or a bursar. The health service's own versions are in statistics.php and health.php.
return [
    'body.indicators.index|schools' => [
        'for' => __('Every form of figures you ask your schools for, such as pupils and teachers or exam results, and how many schools have answered.'),
        'read' => [
            __('Each card is one form: its code, its name, how many lines it has and, if it is not monthly, how often it is filled.'),
            __('The large figure is how many schools have answered, out of those that were given the form. It turns amber while some are missing. A school still being set up is said apart, and counts once its figures are in.'),
            __('The bar shows the same in colour: green for complete, amber for sent with gaps. The empty part is the schools that have not answered.'),
            __('A form filled once a term or once a year shows the term or year that holds the month at the top. "Still open" means it is not over, so nobody is late.'),
            __('"Not given to anyone yet" means no school has been chosen to fill the form. Open it to choose.'),
        ],
        'do' => [
            __('Change the month at the top right, or step back and forth with the arrows.'),
            __('Figures opens the totals. Who has reported names the schools still missing, with whom to call. Analyse draws any line over time.'),
            __('If you may change the statistics: New form starts a form of your own. "Start from an example form" gives you one to change. It is only an example, and no office has approved it.'),
        ],
        'words' => [
            __('Form, line') => __('A form is a set of figures asked for together. Each figure on it is a line, such as "Pupils in Form 1".'),
            __('With gaps') => __('Sent, but some figures were marked "not recorded". They are never counted as zero.'),
        ],
        'ask' => __('Which schools have not sent their statistics for last month?'),
    ],

    'body.indicators.show|schools' => [
        'for' => __('One form: which schools have filled it, which have not and whom to call, the lines it asks for, and who is asked.'),
        'read' => [
            __('The heading says how many schools have answered. Below it, the share that answered and, if a due day is set, the share that came on time.'),
            __('Each school shows "not yet", green "complete" or amber "with gaps", whether its own system sent the figures or they were typed in here, and when.'),
            __('Schools that have not answered come first, with the contact person and a phone number you can tap to call.'),
            __('The lines table shows each line\'s code, how it is split, and how it is read over several months: added up, or the last one. Faded lines are no longer in use.'),
            __('Checks are pairs of figures that must agree, such as candidates who passed at most candidates who sat. A broken check is a question to ask, not proof of a mistake.'),
        ],
        'do' => [
            __('Change the month, term or year at the top right. Figures opens the totals; Analyse draws the lines over time.'),
            __('If you may type in figures: "Type in its figures" for a school whose system does not send them, or "View or correct" for one that has answered.'),
            __('If you may change the statistics: edit the form, add or edit lines, and add or remove checks.'),
            __('"Who reports it" gives the form to every school of the diocese or of a deanery, or only to the schools you tick. Save to apply.'),
        ],
        'words' => [
            __('On time') => __('First sent by the due day of the month after. A later correction does not make it late.'),
            __('Check broken') => __('Two figures that cannot both be right. They are kept as sent; ask the school.'),
            __('Every term, every school year') => __('A term\'s figures are kept under its last month: December, March or August. A school year\'s are kept under August.'),
        ],
        'ask' => __('Which schools should I call about this form, and what is missing?'),
    ],

    'body.indicators.results|schools' => [
        'for' => __('The totals of one form for one month, term or school year, added up over the schools that answered.'),
        'read' => [
            __('An amber note at the top says which schools are left out of the totals because they have not answered. They are never counted as zero.'),
            __('Each line shows its total, how many schools gave it, and in amber how many marked it "not recorded". A school that said the line does not apply to it is counted apart: it has answered. Open "by sex" for boys and girls.'),
            __('A number with decimals, such as an average, shows "per school" instead of a total, because averages cannot be added. Open By school to see each one.'),
            __('The small curve shows that line over the past months, terms or years. Where nothing was sent it leaves a gap.'),
            __('"By level", when shown, gives the totals of each deanery.'),
        ],
        'do' => [
            __('Change the month, term or year at the top right, or Print the page.'),
            __('Report opens the form laid out to print, for one month or for several.'),
            __('Excel downloads the figures as a workbook: how to read it, the totals, each school\'s figures and who answered when.'),
            __('Click By school on a line for a table with the figure of every school.'),
        ],
        'words' => [
            __('Not recorded') => __('The school could not give this figure. It is left out of the total, never counted as zero.'),
            __('Sent by') => __('How many schools gave a figure for the line.'),
        ],
        'ask' => __('How many pupils do we have in all, and which schools are missing from that total?'),
    ],

    'body.indicators.report|schools' => [
        'for' => __('One form with every line on it, for all your schools, one deanery or one school, over the months, terms or years you choose. Made to be printed.'),
        'read' => [
            __('The box at the top says how many answers were expected and how many came, and over several months from how many schools. A line fewer of them gave says so beside its name.'),
            __('Over several months each line is read as it counts. What happened, such as days taught, is added up. A head count, such as pupils or teachers, is the last one each school gave, because they are the same people again each month.'),
            __('A small note beside a line says when it is "the last one given, not added up".'),
            __('A blank is a figure nobody sent. It is never zero.'),
        ],
        'do' => [
            __('Choose whom it is for in the first list: everything you oversee, one deanery, or one school. Choose the months, terms or years beside it.'),
            __('Print gives a clean copy with the form\'s heading, for a meeting.'),
            __('Excel downloads the same report as a workbook, with each school\'s figures and who answered when.'),
            __('If a line adds up what should be taken once, such as pupils, open the line from the form and set "Over several months" to the last one.'),
        ],
        'words' => [
            __('Expected') => __('One answer from each school given the form, for each month, term or year chosen.'),
        ],
        'ask' => __('How do this term\'s pupils compare with last term\'s, deanery by deanery?'),
    ],

    'body.indicators.analyse|schools' => [
        'for' => __('A chart of any line of the form over time, for all your schools, one deanery or one school, with the table behind it.'),
        'read' => [
            __('Above the chart: the line, the period, and the total with how many schools it comes from.'),
            __('A month, term or year nobody sent is left empty in the chart and shows a dash in the table, never zero.'),
            __('When the chart is split by school, it draws the four that sent most; every one is in the table below.'),
            __('The table gives each school over time, with a total for each deanery and for all at the bottom.'),
        ],
        'do' => [
            __('What: pick the line or a rate. For: all your schools, a deanery or one school. Then choose the period.'),
            __('Show: Over time for a chart by month or term, Compare to put the schools or deaneries in order, Reporting rates to see who answers and when.'),
            __('Excel downloads the table behind the chart. Print gives a paper copy.'),
            __('If you may change the statistics: add a rate of your own from two lines, such as pupils divided by teachers.'),
        ],
        'words' => [
            __('Rate worked out here') => __('One figure of the form divided by another, such as pupils per teacher. The schools give nothing more for it.'),
            __('Reporting rate') => __('The share of the schools given the form that answered.'),
        ],
        'ask' => __('Which schools have lost pupils since the start of the year?'),
    ],

    'body.indicators.entry|schools' => [
        'for' => __('The form for one school, to type in its figures when its own system does not send them, or to correct what was sent.'),
        'read' => [
            __('A note at the top says who last sent or typed these figures, and when. Saving here replaces them, and the change is recorded.'),
            __('Lines are grouped by section. Some ask for one figure, some for boys and girls or age groups, some for a choice.'),
            __('A line asked once a term or once a year shows only a note in the other months.'),
            __('After saving, an amber box lists any checks the figures break. The figures are saved all the same; look again before moving on.'),
        ],
        'do' => [
            __('Type each figure. Leave a box empty if it was not recorded: it is kept as "not recorded", never zero. Type 0 only when the answer really is none.'),
            __('In a table of boxes, once one box is filled the empty ones count as 0. If the whole line was not recorded, leave every box empty.'),
            __('The small list beside each line can mark it "not recorded" or "does not apply here".'),
            __('A term or a school year can be filled in from its first day, for the whole of it. A month still to come cannot be saved.'),
        ],
        'words' => [
            __('Not recorded') => __('The figure was not kept. The form shows "with gaps" until it is filled in.'),
            __('Does not apply here') => __('The line does not concern this school, such as Form 1 in a primary school. The form can still be complete.'),
        ],
        'ask' => __('What do I put for a class this school does not have?'),
    ],

    'body.indicators.create|schools' => [
        'for' => __('Start a new form: figures you want your schools to give together. You then add its lines and choose which schools fill it.'),
        'read' => [
            __('Code is a short name in capitals, such as PUPILS-MONTHLY. It cannot change once figures are in.'),
            __('Name in English and French is what everyone sees.'),
            __('How often: every month, every quarter, every term or every school year. The page says which months make a term and a year.'),
            __('Due by day is the day of the month after by which an answer counts as on time. Leave it empty if you set no date.'),
        ],
        'do' => [
            __('Fill in the boxes and press Save. The form opens so you can add its lines and choose who fills it.'),
            __('For figures that seldom change, such as classrooms or desks, choose every school year, so that no school is asked again each month.'),
        ],
        'words' => [
            __('Due day') => __('For a form filled each term with due day 15, the first term is due by 15 January.'),
        ],
        'ask' => __('Should I ask for the number of pupils every month or every term?'),
    ],

    'body.indicators.edit|schools' => [
        'for' => __('Change a form\'s names, how often it is filled, its due day, or stop using it.'),
        'read' => [
            __('The code is greyed out once figures are in, so that they still match.'),
            __('How often cannot change once a figure is in, because the figure would then stand for another length of time. Make a new form then.'),
        ],
        'do' => [
            __('Change what you need and press Save; Cancel returns without changing anything.'),
            __('Untick "In use" to stop asking for it. Its past figures stay.'),
        ],
        'words' => [
            __('On time') => __('First sent by the due day of the month after.'),
        ],
        'ask' => __('What happens to the figures already in if I stop using this form?'),
    ],

    'body.indicators.indicators.create|schools' => [
        'for' => __('Add a line to a form: what is counted, how it is split, how often it is asked, and how it is read over several months.'),
        'read' => [
            __('Kind of figure: a count, a number with decimals such as an average mark, or a choice such as yes or no.'),
            __('Broken down by: not at all, by sex, by age band, both, or age groups you write yourself.'),
            __('How often: each time the form is filled, or only once a quarter, a term or a year, in the last month of it.'),
            __('Over several months: "Take the last" for a head count, such as pupils, teachers or desks. "Add them up" for what happens, such as days taught or meals given. The page suggests one from the name; change it if it is wrong.'),
        ],
        'do' => [
            __('Fill in the code, names and section, choose the kind and the split, then press Save.'),
        ],
        'words' => [
            __('Section') => __('The heading the line sits under on the form, such as Pupils or Teachers.'),
            __('Head count') => __('A count of people or things that are there again next month. Added up over three months, 300 pupils would read as 900.'),
        ],
        'ask' => __('How should I set up a line for pupils who left school during the term?'),
    ],

    'body.indicators.indicators.edit|schools' => [
        'for' => __('Change a line of a form: its names, section, order, how it is read over several months, or whether it is still in use.'),
        'read' => [
            __('An amber note means figures are in for this line: its code, its kind, its split and how often it is asked stay as they are. The rest can still change.'),
            __('Over several months can be put right at any time. No figure has to be typed again: the reports read them the new way at once.'),
        ],
        'do' => [
            __('Change what you need and press Save; Cancel returns without changing anything.'),
            __('Untick "In use" to drop the line from the form. Its past figures stay, and it shows faded.'),
        ],
        'words' => [
            __('Split') => __('How the figure is broken down, such as boys and girls.'),
        ],
        'ask' => __('Can I change how this line is split now that schools have answered?'),
    ],

    'body.capabilities|schools' => [
        'for' => __('Which parts of the monthly report each school\'s system sends. Wherever another page says "doesn\'t send this", this page is the reason.'),
        'read' => [
            __('One row for each school, with how many parts of the report it sends; one column for each part. Parts that apply to none of your schools are left off.'),
            __('Green "sends": it arrives with the monthly report. Grey "not yet": its system cannot produce it yet. Faded "does not apply": it never will for this kind of school.'),
            __('Amber "expected, never sent": it was set up to arrive and nothing has. Either its system cannot produce it yet or a setting is wrong.'),
            __('Sent separately: the daybook and the budget sheet. Amber "stopped" means nothing recent has arrived; the latest month held is shown.'),
            __('At the foot, What each part is explains every column and says what this console cannot show for a school that does not send it.'),
        ],
        'do' => [
            __('Choose one deanery or one type of school at the top, if you have several.'),
            __('Click a school\'s name for its own page.'),
            __('For "expected, never sent", ask the school\'s bursar whether the figures are kept at all. If they are, tell the people who run this console.'),
            __('Read a gap as missing information, never as zero. It closes by itself once the school\'s system sends that part.'),
        ],
        'words' => [
            __('Part of the report') => __('One block of the monthly report, such as Income and spending or Students per class, that a school\'s system sends or does not.'),
            __('Statistics forms') => __('The forms you make under Statistics, when the school\'s own system fills them in. Without it they are typed in on this console.'),
            __('Day by day') => __('The money in and out of each day, once the day has ended, sent inside the monthly report.'),
        ],
        'ask' => __('Which schools do not send their staff or fees yet, and what can I not see because of it?'),
    ],

    'body.guide|schools' => [
        'for' => __('How this console works: what it is, your monthly round, what each page is for, and the words it uses. Come back when a word elsewhere is unclear.'),
        'read' => [
            __('What this console is: each school\'s system sends its month here by itself, signed. The console never changes anything in a school\'s own system.'),
            __('Your monthly round: what to check early each month, in order, starting with which schools have not sent their report.'),
            __('What each page is for lists only the pages you may open. Click a name to go there.'),
            __('Words you will see explains terms such as still open, waived and doesn\'t send this.'),
        ],
        'do' => [
            __('Follow the monthly round in the first days of the month, when last month\'s reports arrive.'),
            __('When something looks wrong, ask the school\'s principal or bursar. If a school has stopped sending, tell the people who run this console.'),
        ],
        'words' => [],
        'ask' => __('What should I check first at the start of the month?'),
    ],
];
