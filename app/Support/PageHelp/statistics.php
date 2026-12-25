<?php

// Help for the statistics pages (App\Support\PageHelp). Plain words for a health service director;
// a secretariat of schools reads schools.php.
return [
    'body.indicators.index|health' => [
        'for' => __('Every statistics form your facilities fill each month (the Ministry\'s RMA, the service\'s own CHS form, any project\'s), and how many have sent it for the month shown. Start your monthly round here.'),
        'read' => [
            __('Each card is one data set: its code, its name and how many lines it has. "Switched off" means facilities no longer report it.'),
            __('The large figure is how many facilities have sent this month, out of those expected. It turns amber while some are still missing. A facility still being set up is said apart, and counts once its figures are in.'),
            __('The bar shows the same in colour: green for complete, amber for sent with gaps. The empty part is the facilities that have not sent yet.'),
            __('"Not given to anyone yet" means no facility has been chosen to report this data set. Open it to choose who does.'),
        ],
        'do' => [
            __('Change the month at the top right, or step back and forth with the arrows. Every card then counts that month.'),
            __('Figures opens the month\'s totals. Who has reported names the facilities still missing, with who to call. Analyse charts any line over many months.'),
            __('If you may change the statistics: load the Ministry RMA 2026, check the Ministry RMA for changes, or start a new data set of your own.'),
            __('If nothing is set up yet and you may change it, "Start with the CHS monthly set" loads 31 standard lines and an example project set, all changeable afterwards.'),
        ],
        'words' => [
            __('Data set') => __('A form filled each month, such as the Ministry\'s RMA; each line on it is an indicator.'),
            __('With gaps') => __('Sent, but some figures were marked "not recorded". They are never counted as zero.'),
            __('Not yet') => __('The facility has not sent this data set for the month shown.'),
        ],
        'ask' => __('Which facilities have not sent their statistics for last month?'),
    ],

    'body.indicators.show|health' => [
        'for' => __('One data set for one month: who has sent it, who is late and who to call, which checks are broken, and the lines it asks for.'),
        'read' => [
            __('The heading says how many facilities have sent. Below it, the reporting rate and, if a due day is set, the share that came on time.'),
            __('Each facility shows red "not yet", green "complete" or amber "with gaps", whether its system sent it or it was typed in here, and when.'),
            __('A grey "late" badge means it first arrived after the due day. An amber "checks broken" badge means some figures break a check listed further down.'),
            __('Facilities that have not sent come first, with the contact person and a phone number you can tap to call.'),
            __('The lines table shows each line\'s code, how it is broken down, whether quarterly, and whether the facility\'s system counts it or it is typed in. Faded lines are no longer in use.'),
            __('Checks are pairs of figures that must agree, such as malaria positives at most malaria tests. A broken check is a question to ask, not proof of a mistake.'),
        ],
        'do' => [
            __('Change the month at the top right. Figures opens the month\'s totals; Analyse charts the lines over time.'),
            __('If you may type in figures: "Type in its figures" for a facility with no computer, or "View or correct" for one that has sent.'),
            __('If you may change the statistics and this data set is your own: edit it, add or edit lines, and add or remove checks.'),
            __('In the same case, "Who reports it" lets you give the data set to a whole body, or tick only the facilities running a project. Save to apply.'),
        ],
        'words' => [
            __('On time') => __('First sent by the due day of the following month. A later correction does not make it late.'),
            __('Check broken') => __('Two figures that cannot both be right. The month is kept as sent; ask the facility.'),
            __('Typed in here') => __('The figures were entered in this console, not sent by the facility\'s own system.'),
            __('Quarterly') => __('A line filled only in March, June, September and December, for the whole quarter.'),
        ],
        'ask' => __('Why does this facility show a broken check this month, and what should I ask them?'),
    ],

    'body.indicators.results|health' => [
        'for' => __('The month\'s figures for one data set, added up across the facilities that sent it, with a year\'s trend for each line. Use it to read the service\'s month.'),
        'read' => [
            __('An amber note at the top names the facilities left out of the totals because they have not sent. They are never counted as zero.'),
            __('Each line shows its total, how many facilities sent it, and in amber how many marked it "not recorded". Those that said it does not apply to them are counted apart: they have answered. Open "by sex and age" for the breakdown.'),
            __('A rate line, such as bed occupancy, shows "per facility" instead of a total, because facilities\' rates cannot be added. Open By facility to see each one.'),
            __('The small curve shows the last 12 months of that line. A month with nothing sent leaves a gap.'),
            __('"By level", when shown, gives the counts for each part of the service beneath yours.'),
            __('After you click By facility, a table shows each facility\'s figure, "not reported", "not recorded" or "does not apply", and whether it was counted or typed in.'),
        ],
        'do' => [
            __('Change the month at the top right, or Print the page.'),
            __('Data set report opens the form laid out as the Ministry prints it, for any run of months, with the DHIS2 export.'),
            __('Excel downloads the month as a workbook: a first sheet saying how to read it, the report, the sex and age tables, each facility\'s figures (the + above a column opens its breakdown) and who reported when.'),
            __('Analyse opens charts of any line over many months.'),
        ],
        'words' => [
            __('Not recorded') => __('The facility could not give this figure. It is left out of the total, never counted as zero.'),
            __('Does not apply') => __('The line does not concern that facility, such as beds at a health post.'),
            __('Sent by') => __('How many facilities gave a figure for the line this month.'),
        ],
        'ask' => __('Which facility accounts for most of this month\'s malaria cases?'),
    ],

    'body.indicators.report|health' => [
        'for' => __('The data set report: every line of the form, section by section with its sex and age columns, added up for the part of the service and the months you choose. Print it or export it to DHIS2.'),
        'read' => [
            __('The box at the top says how many monthly reports were expected and how many came, and over several months from how many facilities. A line fewer of them gave says so beside its name. "On time" appears only when one month is shown.'),
            __('Over several months, each line reads as it counts: events added up, opening stock from the first month, closing stock, beds and staff from the last.'),
            __('Small notes beside a line say "at the start", "at the end", "monthly average", or that a quarterly line is not due in these months.'),
            __('A rate line shows "per facility": it is not added up. Use Analyse to see it. A blank cell is a figure nobody sent.'),
            __('An amber box lists the facilities, lines and breakdown cells with no DHIS2 code yet. They are left out of the export.'),
        ],
        'do' => [
            __('Choose who it is for in the first list: everything you oversee, one body, or one facility. Choose the months with the button beside it.'),
            __('Print gives a clean copy with the form\'s heading, for a meeting or the district.'),
            __('Excel downloads this report, for the same months and the same part of the service, as a workbook: a first sheet saying how to read it, the report, the sex and age tables, each facility month by month, and who reported when.'),
            __('DHIS2 JSON and DHIS2 CSV download the figures for DHIS2, month by month, never totalled. Only facilities and lines with DHIS2 codes are included; nothing is guessed.'),
            __('Where a facility\'s own system offers this form, a link opens it there in a new tab, under your own sign-in there, for the same dates.'),
        ],
        'words' => [
            __('DHIS2 code') => __('The code the district or national DHIS2 team gives a facility, a line or a breakdown cell. Someone must enter it here.'),
            __('Reporting rate') => __('The monthly reports that came, out of those expected from the facilities chosen.'),
            __('Quarterly line') => __('Filled only in March, June, September and December; over several months each quarter is added up.'),
        ],
        'ask' => __('Why are some lines missing from the DHIS2 export, and who gives us their codes?'),
    ],

    'body.indicators.analyse|health' => [
        'for' => __('Charts of any line or computed rate of this data set, over the months you choose, for the whole service, one body or one facility, with the table behind each chart.'),
        'read' => [
            __('Above the chart: the line or rate, the months, and the total for those months with how many facilities it comes from.'),
            __('A computed rate shows its formula. A rate a facility sends itself shows the average of what was sent.'),
            __('A month nobody sent is left empty in the chart and shows "—" in the table, never zero.'),
            __('When the chart is split, it draws the four that sent most; every one is in the table below.'),
            __('The table gives each facility month by month, with subtotals for each part of the service and the total at the bottom.'),
            __('Under Reporting rates, the table shows a green tick for sent, amber "late" for after the due day, and a dash for not sent.'),
        ],
        'do' => [
            __('What: pick the line or computed rate. For: the whole service, a body or a facility. Months: choose the run of months.'),
            __('Show: Over time for a month-by-month chart, Compare to rank facilities or parts of the service, Reporting rates to see who sends and when.'),
            __('The last list ("Lines for" or "Compare") splits the chart: the total, each district (when there is more than one), or each facility.'),
            __('Excel downloads the table behind the chart, with the reporting rates month by month on a second sheet. Print gives a paper copy.'),
            __('If you may change the statistics: add the usual computed rates, add one of your own from line codes, or remove one. Click a rate\'s name to chart it.'),
        ],
        'words' => [
            __('Computed indicator') => __('A rate worked out here from this data set\'s own lines, such as the caesarean rate. Nobody reports it.'),
            __('Numerator, denominator') => __('The lines added up on top, and the lines added up underneath, of a computed rate.'),
            __('Reporting rate') => __('The share of expected facilities that sent the data set each month.'),
        ],
        'ask' => __('How has the caesarean rate changed over the last 12 months, facility by facility?'),
    ],

    'body.indicators.entry|health' => [
        'for' => __('The monthly form for one facility, to type in its figures when it has no computer, or to correct what it sent.'),
        'read' => [
            __('A note at the top says who last sent or typed these figures, and when. Saving here replaces them, and the change is recorded.'),
            __('Lines are grouped by section. Some ask for one figure, some for a table by sex and age, some for a choice.'),
            __('A quarterly line shows only a note, except in March, June, September and December.'),
            __('After saving, an amber box lists any checks the figures break. The figures are saved all the same; look again before moving on.'),
        ],
        'do' => [
            __('Type each figure. Leave a single box empty if it was not recorded: it is kept as "not recorded", never zero. Type 0 only when the answer really is none.'),
            __('In a table of boxes, once one box is filled the empty ones count as 0. If the whole line was not recorded, leave every box empty.'),
            __('The small list beside each line can mark it "not recorded" or "does not apply here". That replaces any figure typed below.'),
            __('Choose the month at the top right, then press Save. Months still to come cannot be saved.'),
        ],
        'words' => [
            __('Not recorded') => __('The figure was not kept. The month shows "with gaps" until it is filled in.'),
            __('Does not apply here') => __('The line does not concern this facility. The month can still be complete.'),
        ],
        'ask' => __('What should I put when the facility kept no register for a line this month?'),
    ],

    'body.indicators.create|health' => [
        'for' => __('Start a new data set: a set of figures facilities report together each month, such as a project\'s. You then add its lines and choose who reports it.'),
        'read' => [
            __('Code is a short name such as GF-MALARIA. Facilities\' systems use it, so it cannot change once figures have been sent.'),
            __('Name in English and French is what everyone sees.'),
            __('Due by day is the day of the following month by which a report counts as on time. Leave it empty until it is known.'),
            __('The DHIS2 codes come from the district or national DHIS2 team. Leave them empty unless you have them.'),
        ],
        'do' => [
            __('Fill in the boxes and press Save. The data set opens so you can add its lines and choose who reports it.'),
            __('Leave "In use" ticked so facilities report it each month.'),
        ],
        'words' => [
            __('Data set') => __('A form filled each month; each line on it is an indicator.'),
            __('Due day') => __('The day of the next month by which a report counts as on time.'),
        ],
        'ask' => __('How do I set up a data set for a new donor project in three facilities?'),
    ],

    'body.indicators.edit|health' => [
        'for' => __('Change a data set\'s names, due day, DHIS2 codes, or switch it off.'),
        'read' => [
            __('The code is greyed out once facilities have sent figures against it, so their reports still match.'),
            __('Due by day sets when reports count as on time, as a day of the following month, 1 to 28.'),
            __('The DHIS2 data set code and the advanced cell codes are used only in the DHIS2 export. A cell without a code is left out of it.'),
        ],
        'do' => [
            __('Change what you need and press Save; Cancel returns without changing anything.'),
            __('Untick "In use" to stop facilities reporting it. Its past figures stay.'),
        ],
        'words' => [
            __('On time') => __('First sent by the due day of the following month.'),
            __('DHIS2 code') => __('A code from the district or national DHIS2 team. Nothing is exported without one.'),
        ],
        'ask' => __('What due day should the RMA have, and what does changing it do to past months?'),
    ],

    'body.indicators.indicators.create|health' => [
        'for' => __('Add a line to a data set: what is counted, how it is broken down, and how often it is filled.'),
        'read' => [
            __('Kind of figure: a count, a number with decimals such as a rate, or a choice such as functional or not.'),
            __('Broken down by: not at all, by sex, by age band, both, or the form\'s own age groups written as printed.'),
            __('How often: every month, or every quarter, filled only in March, June, September and December.'),
            __('Over several months: "Take the last month" for what is still there next month, such as beds or staff in post; "Add them up" for what happens, such as cases and visits.'),
            __('"How a facility\'s system counts it" is technical. Left empty, the line is typed in each month. Ask whoever set up the statistics before filling it.'),
        ],
        'do' => [
            __('Fill in the code, names and section, choose the kind and breakdown, then press Save.'),
            __('Add the DHIS2 data element code if the DHIS2 team has given one; without it the line is left out of the DHIS2 export.'),
        ],
        'words' => [
            __('Indicator, line') => __('One figure on the form, such as new consultations by sex and age.'),
            __('Section') => __('The heading the line sits under on the form, such as Malaria.'),
        ],
        'ask' => __('How should I set up a line for malaria cases in pregnant women?'),
    ],

    'body.indicators.indicators.edit|health' => [
        'for' => __('Change a line of a data set: its names, section, order, DHIS2 code, or whether it is still in use.'),
        'read' => [
            __('An amber note means figures have been sent for this line: its code, kind and breakdown stay as they are. Names, section and counting can still change.'),
            __('"How a facility\'s system counts it" is technical. Empty means the line is typed in each month.'),
            __('The DHIS2 data element code links the line to DHIS2. Without it the line is left out of the export.'),
        ],
        'do' => [
            __('Change what you need and press Save; Cancel returns without changing anything.'),
            __('Untick "In use" to drop the line from the form. Its past figures stay, and it shows faded on the data set.'),
        ],
        'words' => [
            __('Quarterly') => __('Filled only in March, June, September and December, for the whole quarter.'),
            __('Breakdown') => __('How the figure is split, such as by sex and age.'),
        ],
        'ask' => __('Can I change how this line is broken down now that facilities have reported it?'),
    ],

    'body.indicators.starter.update|health' => [
        'for' => __('Before anything changes, see what the current version of the Ministry\'s set would change in your copy, then decide whether to apply it.'),
        'read' => [
            __('"Nothing to change" means your copy already matches the Ministry\'s set.'),
            __('New datasets and Lines to add are what the Ministry added. Lines to update say what would change on each.'),
            __('Left as they are here: lines you changed yourself, or lines with figures already sent whose form would change. These are not touched.'),
            __('Nothing is ever deleted. Facilities receive the changes at their next daily check.'),
        ],
        'do' => [
            __('Apply these changes updates the lines listed for every facility that reports the set. You are asked to confirm first.'),
            __('Back returns to Statistics without changing anything.'),
        ],
        'words' => [
            __('Changed here') => __('A line your service changed after loading it; the Ministry\'s version does not overwrite it.'),
        ],
        'ask' => __('What has the Ministry changed in the RMA, and is it safe to apply?'),
    ],
];
