<?php

// Help for the oversight, money and management pages (App\Support\PageHelp).
// Keys are route names; "|schools" marks the schools panel's version of a page
// whose health version is written elsewhere. Every statement here is checked
// against the page it describes: change the page, change this.

$roleForm = [
    'read' => [
        __("Name the role after the office, such as Deputy Education Secretary, and say in a line what the person does."),
        __("The permissions are grouped by part of the console. You only see the ones you hold yourself, so a role can never give more than you have."),
        __("“See the money” decides whether its holders see cash, fees, budgets and insurers anywhere. Without it, money is left out of every page."),
        __("Seeing what needs looking into and answering it are separate permissions, so an auditor can read without closing anything."),
    ],
    'words' => [
        __("See the money") => __("The permission that shows cash, ledgers, fees, budgets and insurers. People without it see the rest of each page."),
        __("Permission") => __("One thing a role allows, such as “Read daybooks, names included” or “Set the rules”."),
    ],
];

$ruleForm = [
    'read' => [
        __("The rule: a title, any details, its area, which type of facility or school it applies to, and the dates it is in force."),
        __("Months before “In force from” are not judged, so a facility or school whose latest report is older reads as “cannot be checked” until its next one."),
        __("A fee schedule has one line per class and fee, with the amount allowed. A name that differs at a facility or school can be matched later, on its compliance page."),
        __("“What counts as a breach?”: charging more than the amount, or charging more or less than it."),
        __("A rule confirmed by a person has no fee lines: someone records whether each facility or school follows it."),
    ],
    'words' => [
        __("Fee schedule") => __("A rule the system checks by itself, against the fees each facility or school reports charging."),
        __("Rule confirmed by a person") => __("A rule the system cannot measure, such as a meeting held each term. Someone records whether it is followed, and until when."),
    ],
];

$institutionForm = [
    'read' => [
        __("Identity: its name, type and the accounting system it keeps its books in. The type decides which rules and which parts of the report apply to it."),
        __("Its name must differ from every other in your body. Where two share a name, add the town."),
        __("Contact: who to ring when a report stops arriving. It appears as “Who to call” on its page, and beside its name when a month is missing."),
        __("“Warn after how many days without a report”: leave it blank to use your body's setting."),
        __("“Its year starts in” changes no figure, only which twelve months “The year so far” adds up."),
        __("“Live from”: for one still moving to its system. Until that date it is not checked against your rules."),
        __("“Address of its system” only lets you open entries in its own system from here. Nothing here ever changes anything there."),
    ],
    'words' => [
        __("Active") => __("It is expected to send reports, and is warned about when it goes quiet."),
        __("DHIS2 org unit code") => __("The code the district or national DHIS2 team gives a health facility. Without it, the facility is left out of DHIS2 exports."),
    ],
];

$institutionSetup = [
    'read' => [
        __("An amber box at the top means setting up is not finished; until it is, its figures may not compare fairly with others."),
        __("“What its system sends” ticks itself as reports arrive. A part not sent shows as “doesn't send this” on every page, never as zero."),
        __("Connection keys: the key its system uses to send reports here. Without one it cannot send anything, which looks the same as going quiet."),
        __("“Getting started” is the checklist. Some steps tick themselves: the key, the first report, the last finished month, the first daybook and the first budget sheet. The others are ticked by hand."),
        __("“Is it sending?” gives its last report, its last check-in and which months have not arrived. Recent months and recent activity follow."),
    ],
    'do' => [
        __("Click Edit to change its name, type, contact, year or warning days; “See its figures” opens its page."),
        __("Tick a part ahead of time only if its system is expected to send it, then click Save. A part already arriving stays ticked."),
        __("Issue a key, then give the sheet shown to whoever sets up its system: the four values, and what to do after them. “Print this sheet” prints it alone. The secret is shown once only; copy it at once."),
        __("When someone who held the key leaves: Replace it (the old key keeps working for 48 hours), or Revoke it now, giving a reason."),
        __("Use “Copy reference” to pass on its reference, which its system sends with every report."),
    ],
    'words' => [
        __("Connection key") => __("The key and secret its system signs each report with, so the console knows the report is genuine and whose it is."),
        __("Check-in") => __("A short signal its system sends between reports to say it is still connected."),
        __("Gone quiet") => __("A finished month is missing, and no report has arrived for longer than the warning days set for it. A check-in does not count as a report."),
    ],
];

return [

    /* ─────────────────────────── Oversight ─────────────────────────── */

    'body.dashboard|schools' => [
        'for' => __("Where you land. For one month: whether each school's report arrived, whether your rules are followed, what is worth asking about and, if you may see the money, how the money stands."),
        'read' => [
            __("The month is shown at the top right. The page opens on last month, because the current month has not finished and no report is due yet."),
            __("The key figures come first: reports received, schools following your rules, and things to look into. A ✓, ! or ✕ beside each says whether all is well."),
            __("“Waiting for you” comes first when something is: a follow-up given to you or opened by you, a late one given to nobody, or a school whose reply is overdue. Red is past its date."),
            __("Your schools: those that need attention come first, because a report is late, a rule is broken or a question needs action. The others are folded in one line under them. Beside a school that has not sent is the person to call."),
            __("To look into gives one line for each kind of question, with how many schools it is open at. Each is a question to ask, not proof of anything."),
            __("If you may see the money: the totals of income, spending, cash and fees, then each school. A total that is short of a school says so under it, such as “for 33 of 40 schools”. A month sent only in part is counted as it came, and a line in amber under the key figures names it."),
            __("Rules and things to look into are as they stand today. Reports, money and fees are for the month chosen."),
        ],
        'do' => [
            __("Step a month back or forward with ‹ and ›, or click the month to pick another."),
            __("Use the buttons in the coloured band to open Compliance, To look into, All schools together or Statistics, as your role allows, or to print this page."),
            __("Under “Show”, choose one part, such as a deanery, or one type of school. Everything on the page then covers only those schools."),
            __("Click a key figure, a school's name or “See them” to go to the detail behind it. Click a line with ▸ to unfold it."),
            __("On paper the long lists under the totals of money, fees and budgets are printed only if you have unfolded them first."),
            __("Follow the steps under “Start here”, then hide the box with “I know my way, hide this”. The guide can bring it back."),
        ],
        'words' => [
            __("Not received, Only in part") => __("Not received: the month is over and the report has not come. Only in part: it was sent before the month ended and nothing has come since. A month the school had closed by then is whole. In red: the school has gone quiet for longer than allowed. In the first five days of a month nothing is late: it is due by the 5th."),
            __("Doesn't send this") => __("That school's system does not report this figure. It does not mean zero."),
            __("Share paid") => __("How much of the fees expected is no longer owed. Money paid ahead is counted in what was collected and not in this share."),
            __("Books add up") => __("Whether the two sides of every entry in the school's books came to the same total that month. “no”, in red, is worth asking about."),
            __("Year gone, Budget used") => __("How much of the school's budget year has passed, against how much of its spending budget is used. Used well ahead of the year shows in red."),
        ],
        'ask' => __("Which schools have not sent their report this month, and who should I call first?"),
    ],

    'body.findings.index' => [
        'for' => __("Everything the system noticed in the reports and cannot explain, most serious first. Use it to decide what to ask each facility or school, and to record what you learned."),
        'read' => [
            __("Each line is one facility or school and one kind of question. If it was seen in several months, the line says how many."),
            __("The label in front says how serious it is: Act now (red), Needs action (amber) or Worth a look (grey). Answered (green) means someone recorded what happened."),
            __("Click a line to open it: what was seen, and each month it was seen in."),
            __("None of these is proof of wrongdoing. Most have an ordinary explanation; the point is to know it."),
            __("The number beside each tab counts questions, not months: one question seen in twelve months counts once."),
            __("“Asked, waiting” beside a line means somebody has asked and no answer is recorded yet. It is still open. “Reply overdue” means the date given for the reply has passed."),
        ],
        'do' => [
            __("Choose Open, Asked, waiting, Explained, Accepted or All at the top right to see what is still waiting or what was already answered."),
            __("If you have more than one facility or school, choose one in the list, or one part or type, to see only those questions. “About” shows one kind of question everywhere."),
            __("Click Answer beside a month to record what happened, or whom you asked, if your role may answer. If it may only read, click Read the question. Once someone has answered, click Read the answer."),
            __("Print the list with the print button."),
        ],
        'words' => [
            __("Act now, Needs action, Worth a look") => __("How serious a question is. None of them is proof of wrongdoing; each is something to ask."),
            __("Asked, waiting") => __("Somebody asked the facility or school and is waiting for the reply. It stays in the Open list until an answer is recorded. If its figures really change before that, it goes back to not asked: nobody was asked about the new ones."),
            __("Explained") => __("Answered: there is a good reason for what was seen."),
            __("Accepted") => __("Answered: noted, and no further action is needed."),
        ],
        'ask' => __("Which of these should I ask about first, and what might explain them?"),
    ],

    'body.findings.show' => [
        'for' => __("One question the system raised about a facility or school: what it saw, the figures behind it, and what was done about it."),
        'read' => [
            __("The box at the top says what was noticed, how serious it is, where, for which month, and how many times it was noticed."),
            __("“The figures behind it” follow what the facility or school sends while the question is open. Once it is answered they are kept as they stood then, so that the answer can always be read with them."),
            __("If a changed month changes again after the answer, it is asked again. Questions about how much or how many come back when the figure has grown by a quarter, or when another disease or drug is named. The earlier answer stays on the page, with what it was given for."),
            __("A past month can also change because the system that sent it was updated and works a figure out in a new way. When it changes in the days of the update, the question says so and is marked one step less serious. Still ask whether the books were changed as well."),
            __("One payment recorded late, with an older date, changes the total received in every closed month since. Each of these months then has a question of its own, because something else may have changed in it too. If the reason is the same, one answer can be used for all of them."),
            config('findings.rules.daybook_changed.enabled')
                ? __("Money can be put into an old month, or taken out of it, without its accounting entries changing. That shows only in its daybook. The daybook is then asked about, and the question names what is new, gone or another amount. A heading that only got another name is not asked about.")
                : __("Money can be put into an old month, or taken out of it, without its monthly report changing. That shows only in its daybook, and no question is asked about it here. Open the daybook of the month to see what stands in it now."),
            __("On the right: the answer form while it is open and you may answer; once answered, the outcome, the explanation, who answered and when."),
            __("It is a question to ask, not proof of anything."),
        ],
        'do' => [
            __("Click “Open the report this came from” to see the whole month it was found in."),
            __("If your role may answer: choose Explained or Accepted, write what you found out and who you spoke to, then click Record. It is kept with your name."),
            __("If the same question is open for other months, tick “Use this answer for all open months” and every open month gets the same answer. Each month keeps its own record."),
            __("If new figures come in while you are writing, your answer is not recorded for figures you have not seen: the page says so and asks you to read it again."),
            __("If you have asked and have no answer yet, open “No answer yet? Say whom you asked” and write whom you asked and by when you expect the reply. The question stays open and reads “Asked, waiting”."),
            __("An answered question leaves the Open list but is never deleted; anyone who can see it can read the answer."),
            __("Print it with the print button."),
        ],
        'words' => [
            __("Explained") => __("There is a good reason for what was seen."),
            __("Accepted") => __("Noted, and no further action is needed."),
        ],
        'ask' => __("What should I ask about this, and what could explain it?"),
    ],

    'body.compliance.index' => [
        'for' => __("Your rules, such as the fees each facility or school may charge, checked against what each one reports. Use it to see which rule is out of line, where, and by how much."),
        'read' => [
            __("Three counts at the top: Rules broken (red), Cannot be checked (amber) and Complying (green)."),
            __("The table has one row per facility or school and one column per rule. Each cell has a label and a short summary of what was found."),
            __("“does not apply” means the rule is not for that type of facility or school. “not live yet” means it is still moving to its system."),
            __("Only what is recorded in each system is compared. Money collected off the books cannot show here, so a clean board is not proof of a clean facility or school."),
            __("Open follow-ups lists the work still under way, who has it and when it is due. Overdue ones are in red."),
            __("“Not checked today” names the rules that have not started yet or have ended. Nobody is compared with them, so their absence from the table is not a good result."),
        ],
        'do' => [
            __("Click a cell to see that rule at that facility or school in detail, and to act on it."),
            __("Under “Show”, choose one part or one type to see only those."),
            __("Click Rules to see every rule, and to write one if your role may set rules."),
            __("If you may see the money: click New fee schedule to write the fees you allow, if your role may set rules."),
            __("Click a name under Open follow-ups to see the work. You can record how it ended if it was given to you, or if your role may record follow-ups."),
            __("Print the board with the print button."),
        ],
        'words' => [
            __("Rule broken") => __("The figures go against your rule."),
            __("Cannot be checked") => __("The facility or school has not sent what the rule needs, its figures are too old, or nobody has confirmed the rule yet."),
            __("Waived") => __("You allowed an exception, with a reason and an end date."),
            __("Follow-up") => __("A piece of work opened on a rule at one facility or school, given to a person with a due date, and closed when done."),
        ],
        'ask' => __("Which facilities or schools are breaking our rules, and by how much?"),
    ],

    'body.compliance.show' => [
        'for' => __("One rule at one facility or school: what was found, the detail behind it, and what is being done about it."),
        'read' => [
            __("The box at the top gives the result and a summary. If a waiver is in force, it also says what the result would be without it."),
            __("For a fee schedule: each class and fee, for how many students, and the result. Problems come first, shaded red or amber."),
            __("Result: within schedule, above or below schedule, not matched to a line of the rule, or outside this rule."),
            __("If you may see the money: what is charged, what is allowed and the difference are shown too."),
            __("For a rule confirmed by a person: who confirmed it, what they found, and until when it holds."),
            __("Follow-up and Waiver show the work opened on this rule here, and any exception allowed."),
        ],
        'do' => [
            __("Where a fee is named differently from your rule, choose under “Counts as” which line it is, then click Save matching. It stays matched. (If your role may set rules.)"),
            __("If many fees are not covered by this rule, put all that are left in one class, or all that are left, outside the rule with one click. (If your role may set rules.)"),
            __("Record what you found for a rule confirmed by a person: followed or not, how you know, and until when. (If your role may record follow-ups.)"),
            __("Open a follow-up: what needs doing, who has it, when it is due. The console shows it to that person until it is closed. You can give it to somebody else or change its date later; each change is kept."),
            __("Close a follow-up by saying how it ended. The person it was given to can always do this."),
            __("Grant a waiver with a reason and an end date, or end one early. (If your role may allow exceptions.)"),
        ],
        'words' => [
            __("Not matched") => __("The facility or school names this class or fee in a way the rule does not recognise. Match it under “Counts as”."),
            __("Outside this rule") => __("A fee you have said this rule does not cover. It is left out of the check."),
            __("Waiver") => __("An approved exception, with a reason and an end date. The rule applies again once it ends."),
        ],
        'ask' => __("Why is this rule broken here, and what should I ask them?"),
    ],

    'body.compliance.regulations.index' => [
        'for' => __("Every rule your facilities or schools are expected to follow, in force or retired."),
        'read' => [
            __("Each rule shows its area, how it is checked, which type it applies to, the dates it starts and ends, and whether it is checked today: “starts on” a date, in force, “ended on” a date, or retired."),
            __("“The system, N fees” is a fee schedule checked by itself. “A person” is a rule someone confirms."),
            __("Retired rules are greyed out. They are kept, because a follow-up or waiver may point at them."),
        ],
        'do' => [
            __("Click “New rule, confirmed by a person” to write a rule, if your role may set rules."),
            __("If you may see the money: click New fee schedule to write the fees you allow. Only people who may see the money can write or change a fee schedule."),
            __("Click Edit to change a rule. How it is checked cannot be changed afterwards."),
            __("Click Copy for next year when a new year begins: the rule is copied with its lines and with each facility's or school's matching, and this one ends the day before the new one starts."),
            __("Click Retire to take a rule off the board for every facility or school, or Restore to bring it back."),
        ],
        'words' => [
            __("In force, retired") => __("In force rules are checked on the Compliance board. Rules that have not started, have ended or are retired are not checked, but are never deleted."),
        ],
        'ask' => __("Which of our rules have no facility or school breaking them?"),
    ],

    'body.compliance.regulations.create' => [
        'for' => __("Write a new rule. Once it is put in force, every facility or school it applies to is compared with it at once."),
        'read' => $ruleForm['read'],
        'do' => [
            __("For a fee schedule, choose a facility or school under “Start from what … charges” to fill in its amounts, then change them to what you allow."),
            __("Add a line for each class and fee; remove the ones you do not need."),
            __("Click “Put in force”. The rule is checked from the date it takes effect: at once if that date has come, otherwise from that day. The message after saving says which."),
        ],
        'words' => $ruleForm['words'],
        'ask' => __("How should I set up a fee schedule, and what counts as a breach?"),
    ],

    'body.compliance.regulations.next' => [
        'for' => __("Make next year's rule from this one, so that nobody has to type it or match the fees again."),
        'read' => [
            __("The new rule gets the same area, type, lines and amounts, and the same matching for each facility or school."),
            __("This rule ends the day before the new one starts, so there is never a day with both. It is kept, with everything recorded on it."),
            __("Waivers, follow-ups and confirmations stay with this rule. They are not copied."),
        ],
        'do' => [
            __("Check the name and the date the new rule starts, then click the button to copy it."),
            __("The new rule opens for editing: change the amounts that are different next year, and save."),
        ],
        'ask' => __("What should I change in a fee schedule when a new year begins?"),
    ],

    'body.compliance.regulations.edit' => [
        'for' => __("Change a rule you already have. The Compliance board is checked again against the changed rule."),
        'read' => $ruleForm['read'],
        'do' => [
            __("Change the dates, the amounts or the lines, then click Save changes."),
            __("How a rule is checked cannot be changed. To check it another way, write a new rule and retire this one."),
            __("To stop a rule altogether, retire it on the Rules list rather than emptying it."),
        ],
        'words' => $ruleForm['words'],
        'ask' => __("If I change this amount, which facilities or schools would break the rule?"),
    ],

    /* ───────────────────────────── Money ───────────────────────────── */

    'body.consolidation' => [
        'for' => __("Every facility's or school's income and spending for one month, or from the start of a year up to that month, added up by account class, with cash. Shown only to people who may see the money."),
        'read' => [
            __("Which facilities or schools are in the totals comes first. One whose figure is missing is left out, never counted as zero. Click “Which ones” for the names, by reason, with how long each has been silent."),
            __("Over several months, “Months counted” is in amber where one or more did not come, or came without income and spending. Those months are not in the totals, and “Which months are missing” names them."),
            __("A month sent before it ended, with nothing after it, is only part of that month. Its amounts are counted as they came, and a line in amber names it."),
            __("Income and Spending are by account class, with how many facilities or schools each amount comes from. “Total for 3 of 4” means one is left out."),
            __("Income less spending and Cash at the end of the month follow, saying “From N of M only” when someone is missing. Cash is as it stood at the end of the last month, never a sum."),
            __("By facility or school shows each one's share, so a total can be traced back."),
            __("The classes are each one's own. They may book the same kind of money under different classes, so compare by class with care."),
        ],
        'do' => [
            __("Change the month at the top right."),
            __("Under “Months”, choose the month alone or the year up to it. Each year that is kept is offered, with how many keep it."),
            __("Where it is offered, choose one part of your body or one type; every total then covers those alone, and so do the downloads."),
            __("Click a name to open everything it sent for that month."),
            __("Click Download PDF for a copy to print or send, or Download for Excel for a workbook, if your role may. Both say who is left out, and each download is recorded."),
        ],
        'words' => [
            __("Account class") => __("A heading in the chart of accounts, such as 70 to 79 for income and 60 to 69 for spending, named in each one's own words."),
        ],
        'ask' => __("Who is missing from this month's totals, and what difference would they make?"),
    ],

    'body.budgets.compare' => [
        'for' => __("Every facility's or school's budget for the year, side by side on its totals: what each planned and how far it has got. Shown only to people who may see the money."),
        'read' => [
            __("One card per facility or school. Each bar is how much of a total is used; the upright mark on it is how much of its budget year has gone."),
            __("“ahead of the year” in red: spending more than 10 points past the year gone. “behind the year”: income more than 10 points short of it."),
            __("Planned for the year and So far give the surplus or deficit; a deficit is in red."),
            __("The table sets the totals side by side. Budget years can differ, so their totals may cover different twelve months."),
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
            __("Year gone") => __("How much of that facility's or school's own budget year has passed by the end of the month."),
            __("Capital") => __("Spending on things that last, such as buildings and equipment, budgeted apart from day-to-day spending."),
        ],
        'ask' => __("Which budgets are being spent faster than the year is passing?"),
    ],

    'body.daybook.compare' => [
        'for' => __("The daybooks of all your facilities or schools side by side over several months, so you can see how each one earns and spends. Shown only to people who may see the money."),
        'read' => [
            __("Built from every line in each daybook, but no person is named. They differ in size, so the percentages compare better than the totals."),
            __("Check “Months sent” first: in amber when a facility or school has not sent every month, so its totals cover less time."),
            __("A month sent before it ended, with nothing after it, is only part of that month. Its amounts are counted as they came, and a line in amber names it."),
            __("Side by side gives money in and out, what patients paid, staff pay and other spending. “not shown apart” means the daybook does not say which money came from patients. Where salaries are not paid through payroll, they are counted in other spending."),
            __("How each compares: the share of income from patients, of spending on staff pay, and of money in taken as cash. A dash means it cannot be worked out."),
            __("What each spends most on uses its own headings, so names can differ. Month by month shows money in on top and money out under it, or “not sent”."),
            __("One heading: pick a heading as it is named in the daybooks, and see what came in or went out under it, month by month."),
        ],
        'do' => [
            __("Choose the months at the top right: last 6 months to begin with, or another choice, or months of your own (up to 36)."),
            __("Where it is offered, choose one part of your body or one type; every figure then covers those alone."),
            __("Click a name to read that daybook line by line, if your role may read daybooks."),
            __("Print the page with the print button, or click “Download for Excel” for the same tables in a workbook."),
        ],
        'words' => [
            __("Money in taken as cash") => __("The share of money received as physical cash, counting only lines whose method of payment was recorded."),
            __("Not through payroll") => __("Salaries paid as ordinary spending, not through the payroll, so they cannot be shown apart."),
        ],
        'ask' => __("Which facility or school spends the largest share on staff pay, and is that unusual?"),
    ],

    /* ───────────────────────── Schools and their pages ───────────────────────── */

    'body.institutions.index|schools' => [
        'for' => __("The list of your schools, which months each has not sent, and whom to call about it. Open one for its own page."),
        'read' => [
            __("Its monthly reports: “up to date” in green means the last finished month is in and none before it is missing. Otherwise the months not received are named."),
            __("In the first five days of a month, the month just finished is due and not yet late."),
            __("Beside a school with a month missing: whom to call, and when its computer was last in touch. In touch but not sending is a question about the reports, not about the computer."),
            __("Parts sent: how many parts of the monthly report it sends, of those that apply to it, such as 6 / 9."),
            __("“Being migrated, not checked until” a date: it has not started yet, so nothing is expected of it."),
        ],
        'do' => [
            __("Choose a deanery or a type at the top to see only those schools."),
            __("Click a name to open the school's page. Click a number to ring it."),
            __("Click “Set up” to see its connection, keys and checklist, if your role may manage schools."),
            __("Click “Add a school” to enrol a new one, if your role may."),
        ],
        'words' => [
            __("Red, amber") => __("Amber: a month is missing. Red: no report has arrived for longer than the days your body allows. Call it: a school that sends nothing tells you nothing."),
            __("Switched off") => __("A school no longer expected to report. It stays in the list with its history, and is left out of the Overview's counts."),
        ],
        'ask' => __("Which schools have a month missing, and who do I call?"),
    ],

    'body.institutions.show|schools' => [
        'for' => __("One school's page: whether its report arrived, whether it follows your rules, what to ask about, its money if you may see it, and the notes on it."),
        'read' => [
            __("The lines at the top say, with a coloured dot, whether the month's report arrived and is closed, how the school stands on your rules, and what to look into."),
            __("The tiles open its deeper pages: the full month, and, as your role allows, the year so far, the daybook, the budget sheet and the staff list."),
            __("Not up to date: the months missing are named there, and when its computer was last in touch is said apart. A check-in is not a report."),
            __("If you may see the money: four figures for the month, the money by account class, and income less spending month by month. A dashed gap is a month with no figures, not zero."),
            __("If you may see the money: where a school does not send its accounts, the account classes say so instead of showing zero, and the daybook has what it does send."),
            __("“Recently from this school” shows what has arrived: received, corrected, refused, checked in, gone quiet or back in touch."),
            __("At the foot, links open the school's own system for the detail. You need your own login there."),
        ],
        'do' => [
            __("Change the month at the top right; only months it has sent can be picked."),
            __("Ring the person under “Who to call”. If your role may, add or change the name, the number and the e-mail there."),
            __("Add a note after a visit, call or meeting, if your role may. Notes are kept with your name, never deleted, so everyone sees what was already asked."),
            __("Click Manage for its connection and settings, if your role may."),
        ],
        'words' => [
            __("Still open, closed") => __("A month still open may change as the school finishes its books. A closed month should not change."),
            __("Sent N times") => __("The school corrected the month and sent it again. Every version is kept, so the change can be seen."),
            __("Points to check") => __("Things noticed when the report arrived. The report was kept; these are questions for the school."),
        ],
        'ask' => __("How is this school doing this month, and what should I ask the bursar?"),
    ],

    'body.institutions.monthly|schools' => [
        'for' => __("Everything one school sent for one month, including what it does not send. Use it to read the month in full."),
        'read' => [
            __("The top says when it was sent, whether the month is closed or still open, which version this is, and whether it is unchanged since it arrived."),
            __("Red “Points to check” were noticed on arrival. Something the school does not send says so and is never shown as zero."),
            __("If you may see the money: money in and out by account class, cash, what is owed by age, fees for the year, staff pay, budget and the bank check."),
            __("Students per class and Staff are counts, with no student named. The staff list with names opens only for roles allowed to see it."),
            __("If you may see the money: when the cash at the start of the month is not the cash the month before ended with, “Points to check” gives both amounts and the difference."),
            __("The month's questions and earlier versions come last. If you may see the money, the fees it charges (what your fee rules check) and how its books were kept come before them."),
        ],
        'do' => [
            __("Change the month at the top right; only months it has sent can be picked."),
            __("If you may see the money, click “The year so far” for the months added up."),
            __("Open the budget sheet or staff list from the links inside the page, if your role allows."),
            __("If the month was sent more than once, open an earlier version from the list at the foot. If you may see the money, “What changed” sets two versions side by side."),
            __("Print the month with the print button."),
        ],
        'words' => [
            __("Received, but not set against any fee") => __("Money the school received that pays none of the fees it has charged: it may be paid ahead, held as a credit, or not yet given to a student's fee. Ask what it is for."),
            __("Fees for the year") => __("What the school expects in fees for the school year, what it has collected and what is still owed, by class and by fee. No student is named."),
            __("Collected") => __("All the money received for fees and kept, also what is paid ahead or held as a credit, and what was paid before the school began to use its system."),
            __("% paid") => __("How much of the fees charged is no longer owed. Money paid ahead does not raise it, so it can be less than collected divided by expected."),
            __("Bank statement check") => __("The school's books set against its bank statement: the one record the bursar does not write. A difference is worth asking about."),
            __("Entered but never posted") => __("Entries started and left unfinished. A pile of them can hide a month that does not add up."),
            __("Signed, unchanged") => __("The report was signed by the school's system. If what is stored no longer matches, a red warning says not to rely on it."),
        ],
        'ask' => __("What stands out in this school's month, and what should I ask about it?"),
    ],

    'body.institutions.annual|schools' => [
        'for' => __("One school's year so far: its monthly income and spending added up by account class. Shown only to people who may see the money."),
        'read' => [
            __("First, which months arrived. Green means arrived with income and spending (click to open it). Amber is missing, or came without income and spending. Amber with ½ is in the totals but is not the whole month. Dashed is still to come."),
            __("If a month is missing, the totals leave it out. The real income and spending are then likely to be higher than shown. If none of the earlier months came, their column says “not sent”."),
            __("Three figures: income so far, spending so far, and income less spending so far."),
            __("Each table shows, per account class, the chosen month, the earlier months and the year so far."),
            __("The year starts in the month set for the school; if none is set, when its budget year starts; failing that, when your body's year starts. A note says so when the month set and the budget year differ."),
        ],
        'do' => [
            __("Change the month at the top right to see the year up to another month."),
            __("Click “Everything sent for …” to open the month in full."),
            __("Use the links at the foot for the daybook and the budget sheet."),
        ],
        'words' => [
            __("Earlier months") => __("The months of the year before the one chosen, added up. The note under the table says if any are missing."),
        ],
        'ask' => __("How does this school's year compare with its budget so far?"),
    ],

    'body.institutions.budget' => [
        'for' => __("One facility's or school's own budget sheet for the year, line by line, against what has come in and gone out so far. Shown only to people who may see the money."),
        'read' => [
            __("Four figures: the budget year and its dates, how much of the year has gone, how much of the spending budget is used, and how much budgeted income has arrived."),
            __("Spending used more than 10 points ahead of the year gone shows in red."),
            __("Each line: budget, this month, so far, what is left (or still to come for income) and the share used. A heading includes the lines under it."),
            __("A line shaded red is “over budget”, or “spent with no budget”."),
            __("If nothing is budgeted yet, spending can be seen but not measured against a plan."),
            __("Rows under “Why the daybook shows other amounts” are not budget lines: they lead from the income and spending of the budget to the money that moved."),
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

    'body.institutions.daybook' => [
        'for' => __("Every entry in one facility's or school's books for a month, line by line, as it recorded them. Shown only to roles that may read daybooks and see the money."),
        'read' => [
            __("Four figures at the top: money in, money out, in less out (red if more went out), and the number of entries."),
            __("Each line gives the date, reference, description, budget line, how it was paid, and the amount in or out."),
            __("The figures at the top follow your search and filters, so they add up only the lines shown."),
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
            __("Daybook") => __("Every entry in the books for a month, line by line, as recorded."),
            __("Budget line") => __("The heading of its own budget the entry was booked to."),
            __("Version") => __("If the month was corrected after it was first sent, the note at the foot says so; earlier versions are kept."),
        ],
        'ask' => __("What were the largest payments out this month, and to whom?"),
    ],

    'body.institutions.staff' => [
        'for' => __("Who was on one facility's or school's books at the end of a month: staff number, name, department and post. Never pay. Shown only to roles that may see the staff list."),
        'read' => [
            __("The counts at the top: how many staff, departments and posts."),
            __("“Since” and a month: who is new and who is gone since the list before this one. People are matched by staff number, or by name, so someone whose name was corrected can look new."),
            __("“not recorded” means the facility or school has not filled that in on its own system."),
            __("Every opening of this list is recorded in Activity."),
            __("If no list was sent, that does not mean it has no staff; its system may not send one yet."),
        ],
        'do' => [
            __("Search for a name or staff number, or choose a department or post, then click Show. Clear removes them."),
            __("Click how many people are new to see only those."),
            __("Change the month at the top right; only months with a staff list can be picked."),
            __("Click “Download for Excel” for a workbook: everyone in post with number, department and post, and a count by department."),
        ],
        'words' => [
            __("Post") => __("The job a person holds, as the facility or school names it."),
        ],
        'ask' => __("How many staff does each department have, and has that changed?"),
    ],

    /* ───────────────────────────── Manage ───────────────────────────── */

    'body.activity' => [
        'for' => __("The record of who did what in this console, newest first: sign-ins, pages opened, downloads, answers and changes. Use it to check who looked at what."),
        'read' => [
            __("Each line says when, who, and what they did, in plain words."),
            __("Opening a daybook, a staff list or a facility's or school's page is recorded, with the month opened."),
            __("A line about several at once says which: all of them, those of one part, or one alone. Lines from before this was recorded do not say it."),
            __("Nothing can be removed from this record. It covers your body and the parts inside it."),
            __("Only what people did is shown, unless you ask for what the console did by itself too."),
        ],
        'do' => [
            __("Choose a person, a kind of activity, or a facility or school, then click Show."),
            __("Tick “Include what the console did by itself” to see its own entries as well."),
            __("Use the page links at the foot for older entries; print with the print button."),
        ],
        'words' => [
            __("Pages opened") => __("Openings of a facility's or school's page, a daybook, a staff list or a question to look into."),
            __("Connection keys") => __("Keys issued, replaced or revoked for a facility's or school's system."),
        ],
        'ask' => __("Who opened the daybooks or staff lists this month?"),
    ],

    'body.manage.users.index' => [
        'for' => __("Everyone who can sign in to this console, with their roles and whether their account is in use. Use it to add people, change what they may do, or stop their access."),
        'read' => [
            __("Each person shows their name, email and roles. “sees … only” under a role means the person is held to that one institution, whatever their roles."),
            __("Status: active, invitation pending (they have not opened their link yet), or deactivated (they cannot sign in)."),
            __("“Part of” appears when your body has parts, such as deaneries, and says where each person sits."),
            __("Nobody is ever deleted, only deactivated, so names stay on what they answered or changed."),
        ],
        'do' => [
            __("Click “Add a person” to give someone access, if your role may."),
            __("Change roles or Set a new password for someone else. You cannot change yourself, nor anyone who holds permissions you do not."),
            __("New link makes a fresh invitation link for someone who has not accepted theirs. Copy it from the box shown and send it to them."),
            __("Deactivate stops someone signing in at once; Reactivate lets them back."),
        ],
        'words' => [
            __("Role") => __("A set of permissions, such as “See the money”. A person can hold more than one."),
            __("Sees one only") => __("Held to one institution: its pages, figures and files, and nothing of the others. An Institution Liaison always is; anybody else can be, such as its own bursar."),
        ],
        'ask' => __("Who here can see the money, and who can answer things to look into?"),
    ],

    'body.manage.users.create' => [
        'for' => __("Give someone access to this console, and choose what they may see and do."),
        'read' => [
            __("Who: their full name and email. They sign in with that email."),
            __("“Looks after” appears when your body has parts: they see the part you choose and everything inside it."),
            __("Roles: tick one or more. You can only give roles within what you hold yourself."),
            __("“Sees only”: choose one institution and they see that one and nothing of the others, whatever their roles. Leave it empty for someone who looks after all of them."),
        ],
        'do' => [
            __("Set a first password now (at least 10 characters) and give it to them in person or by phone. Leave “Ask them to choose their own” ticked."),
            __("Or choose “Send them a link instead”: after saving, copy the one-time link shown and send it. It works for 14 days."),
            __("Click Save. With a password, the account works at once."),
        ],
        'words' => [
            __("See the money") => __("The permission that shows cash, ledgers, fees, budgets and insurers. Give it only to roles that need it."),
            __("Institution Liaison") => __("A role for the contact at one institution. “Sees only” must be filled in for it."),
        ],
        'ask' => __("Which role should I give a new finance officer?"),
    ],

    'body.manage.users.edit' => [
        'for' => __("Change the roles of one person, and whether they see one institution or all of them."),
        'read' => [
            __("Tick the roles they should hold. A person can hold more than one; you can only give roles within what you hold yourself."),
            __("“Sees only”: the one institution they are held to, whatever their roles, or empty for all of them. Emptying it lets them see all."),
        ],
        'do' => [
            __("Click Save changes. It applies to what they can open from then on."),
            __("You cannot change your own roles; ask another administrator."),
            __("To stop their access altogether, use Deactivate on the People list."),
        ],
        'words' => [
            __("Role") => __("A set of permissions. What each allows is listed on the Roles page."),
        ],
        'ask' => __("What will this person be able to see with these roles?"),
    ],

    'body.manage.users.password' => [
        'for' => __("Set a new password for someone who has forgotten theirs, or whose invitation link was lost."),
        'read' => [
            __("The password needs at least 10 characters, typed twice."),
            __("Leave “Ask them to choose their own password” ticked, so the one you set is used only to get in."),
        ],
        'do' => [
            __("Click Set password, then give it to them in person or by phone, never by a message others can read."),
        ],
        'words' => [],
        'ask' => __("How do I make sure only this person knows their new password?"),
    ],

    'body.manage.roles.index' => [
        'for' => __("The roles in this console and what each allows. Use it to see who holds what, and to make roles that fit your own offices."),
        'read' => [
            __("Standard roles come with the console; “Your own” are the ones your body made."),
            __("People is how many hold the role. Permissions is how many things it allows; rest the pointer on the number to list them."),
        ],
        'do' => [
            __("Click New role to start from nothing, or Copy to start from an existing role, such as a standard one."),
            __("Edit or Delete your body's own roles. Standard roles can be copied but not changed."),
            __("A role still held by people cannot be deleted; move them to another role first."),
            __("You cannot change a role that allows more than you hold yourself."),
        ],
        'words' => [
            __("See the money") => __("The permission that shows cash, ledgers, fees, budgets and insurers. Without it, money is left out of every page."),
        ],
        'ask' => __("Which roles can answer things to look into, and which can see the money?"),
    ],

    'body.manage.roles.create' => [
        'for' => __("Make a role for an office in your body. Then give it to people on the People page."),
        'read' => $roleForm['read'],
        'do' => [
            __("Tick what the role should allow, then click Create role."),
            __("Started from Copy? The ticks are the copied role's; change them as needed."),
        ],
        'words' => $roleForm['words'],
        'ask' => __("Which permissions does a deputy education secretary need?"),
    ],

    'body.manage.roles.edit' => [
        'for' => __("Change what one of your body's own roles allows."),
        'read' => $roleForm['read'],
        'do' => [
            __("Change the ticks, then click Save changes. It applies at once to everyone holding the role."),
            __("The change is recorded in Activity."),
        ],
        'words' => $roleForm['words'],
        'ask' => __("Who would lose access if I untick this permission?"),
    ],

    'body.manage.institutions.create' => [
        'for' => __("Enrol a new facility or school in this console. Its system will then send its reports here by itself."),
        'read' => $institutionForm['read'],
        'do' => [
            __("Fill in at least its name, type and accounting system, then click “Add institution”."),
            __("Next, on its setup page, issue a connection key and give it, with its reference, to whoever sets up its system."),
        ],
        'words' => $institutionForm['words'],
        'ask' => __("What do I need from a new facility or school before I enrol it?"),
    ],

    'body.manage.institutions.edit' => [
        'for' => __("Change a facility's or school's details: its name, type, contact, year, warning days or whether it is active."),
        'read' => $institutionForm['read'],
        'do' => [
            __("Change what you need, then click Save changes."),
            __("Untick “Active” only if it is no longer expected to send reports. Nothing it sent is deleted."),
            __("Moved to another part? Change “Part of”: its reports, daybooks, budget sheets, questions and notes go with it."),
        ],
        'words' => $institutionForm['words'],
        'ask' => __("What happens to its reports if I change its type?"),
    ],

    'body.manage.institutions.show' => [
        'for' => __("One facility's or school's setup: what its system sends, its connection keys, its getting-started checklist, and whether it is sending."),
        'read' => $institutionSetup['read'],
        'do' => $institutionSetup['do'],
        'words' => $institutionSetup['words'],
        'ask' => __("Why has this facility or school stopped sending, and what should I check?"),
    ],

    /* ───────────────────────────── Operator ───────────────────────────── */

    'admin.dashboard' => [
        'for' => __("The operator's view of the whole platform: how many bodies, institutions and reports there are, whether the background work is running, and what has arrived lately."),
        'read' => [
            __("Three counts at the top: bodies, institutions and current reports."),
            __("System health: reports waiting, the daily silence check and failed jobs. A box outlined in red needs attention."),
            __("Reports waiting for more than 5 minutes mean the worker has stopped, so reports will not reach the consoles."),
            __("A silence check not run for over 26 hours means a facility or school that goes quiet will not raise a question. Failed jobs should stay at zero."),
            __("Bodies are shown as a tree, each with how many institutions it owns. Recent ingest activity lists the latest events from institutions' systems."),
        ],
        'do' => [
            __("Use the menu for Bodies, Enrolment, People and the AI assistant."),
            __("If a health box is red, ask whoever runs the server to restart the background work."),
        ],
        'words' => [
            __("Ingest") => __("A report arriving from an institution's system and being checked and stored."),
            __("Silence check") => __("The daily look for institutions that have stopped reporting."),
        ],
        'ask' => __("Is anything on the platform stuck or failing right now?"),
    ],

    'admin.bodies.index' => [
        'for' => __("Every body on the platform, such as an archdiocese, a diocese or a deanery, shown as a tree."),
        'read' => [
            __("Each row gives the body's type, how many institutions it owns directly, how many bodies it contains, its fiscal year and whether it is active."),
            __("A body inside another is indented under it. The body above sees everything beneath."),
        ],
        'do' => [
            __("Click New body to create a top-level one, or “Add inside” to create one within a body."),
            __("Click a name to open the body."),
            __("Click “View as this body” to see its console as its people do. The view is read-only, and it is recorded."),
        ],
        'words' => [
            __("Body") => __("The organisation that owns institutions. It may contain other bodies."),
        ],
        'ask' => __("Which bodies have no institutions yet?"),
    ],

    'admin.bodies.show' => [
        'for' => __("One body: its institutions, the bodies inside it, its people, its details and its sign-in page."),
        'read' => [
            __("Institutions owned directly by this body, with their system, reports and last month."),
            __("People: its own users, and any invitation still pending."),
            __("Details: fiscal year, currency, silence threshold and where it is."),
            __("Sign-in page: its address and its own domain, and whether each is ready."),
            __("Danger zone: a body holding institutions or other bodies cannot be deleted; deactivate it from Edit instead."),
        ],
        'do' => [
            __("Use the buttons at the top to enrol an institution, add a body inside, edit it, or view as this body."),
            __("Click “Invite somebody” to add a person to this body."),
        ],
        'words' => [
            __("Silence threshold") => __("How many days without a report before an institution counts as gone quiet."),
        ],
        'ask' => __("Is this body's sign-in address working?"),
    ],

    'admin.bodies.create' => [
        'for' => __("Create a body: the organisation that owns institutions, at the top level or inside another body."),
        'read' => [
            __("“What it manages” decides its whole console: schools, health, both in separate panels, or a business with its branches. Inside another body, leave it empty to inherit."),
            __("“Sits inside”: leave it empty for a top-level body."),
            __("Sign-in page: its own address, an optional domain it owns, and a line under its name."),
            __("Reporting: fiscal year start, currency and the silence threshold in days."),
            __("Appearance: an optional crest and accent colour; a body inside another inherits them."),
        ],
        'do' => [
            __("Fill in at least the name, country, currency and fiscal year start, then save."),
            __("Then enrol its institutions and invite its people from the body's page."),
        ],
        'words' => [
            __("Silence threshold") => __("How many days without a report before an institution counts as gone quiet. Blank uses the platform default."),
        ],
        'ask' => __("What should I choose under “What it manages”?"),
    ],

    'admin.bodies.edit' => [
        'for' => __("Change a body's name, what it manages, its sign-in page, its reporting settings or its appearance."),
        'read' => [
            __("Changing “What it manages” changes its whole console: its menu, overview, words and which institutions it may hold."),
            __("The fiscal year only changes how its year is added up; institutions always report calendar months."),
            __("You can switch off the AI assistant for this body here."),
        ],
        'do' => [
            __("Change what you need, then save."),
            __("Untick Active to deactivate it. Its data is kept; nothing is deleted."),
        ],
        'words' => [],
        'ask' => __("What changes for its people if I change what it manages?"),
    ],

    'admin.institutions.index' => [
        'for' => __("Every institution enrolled on the platform, across all bodies."),
        'read' => [
            __("Each row gives its body, type, system, how many report parts are declared, whether a key is issued, and its last report."),
            __("A key marked “none” in amber means it cannot send anything, which looks the same as going quiet."),
        ],
        'do' => [
            __("Filter by body or system; Clear removes the filters."),
            __("Click a name to open its setup page, or “Enrol institution” to add one."),
        ],
        'words' => [
            __("Declared") => __("The parts of the monthly report it sends or is expected to send, of those that apply to its type."),
        ],
        'ask' => __("Which institutions have no connection key yet?"),
    ],

    'admin.institutions.create' => [
        'for' => __("Enrol a new institution in a body. Its system will then send its reports here by itself."),
        'read' => $institutionForm['read'],
        'do' => [
            __("Choose the body it belongs to, fill in at least its name, type and system, then click “Add institution”."),
            __("Next, issue a connection key on its setup page and pass on the four values shown."),
        ],
        'words' => $institutionForm['words'] + [
            __("Contract version") => __("The report format it uses. It updates itself to whatever the institution actually sends."),
        ],
        'ask' => __("Which system should this institution use?"),
    ],

    'admin.institutions.edit' => [
        'for' => __("Change an institution's details, its body, its system settings or whether it is active."),
        'read' => $institutionForm['read'],
        'do' => [
            __("Change what you need, then click Save changes."),
        ],
        'words' => $institutionForm['words'] + [
            __("How it runs") => __("Hosted online, or installed on campus and reached through cloudflared. Either way it sends its own reports."),
        ],
        'ask' => __("What happens if I move this institution to another body?"),
    ],

    'admin.institutions.show' => [
        'for' => __("One institution's setup: what its system sends, its connection keys, its getting-started checklist, and whether it is sending."),
        'read' => $institutionSetup['read'],
        'do' => $institutionSetup['do'],
        'words' => $institutionSetup['words'],
        'ask' => __("Why has this institution stopped sending, and what should I check?"),
    ],

    'admin.users.index' => [
        'for' => __("Everyone who can sign in, across every body. Use it to add people, change their roles, or stop their access."),
        'read' => [
            __("Each person shows their body, roles and status: active, invitation pending, or deactivated."),
            __("Nobody is ever deleted, only deactivated, so names stay on what they answered or changed."),
        ],
        'do' => [
            __("Choose a body to see only its people."),
            __("Add a person, Change roles, Set a new password, New link for a pending invitation, or Deactivate and Reactivate."),
        ],
        'words' => [
            __("Invitation pending") => __("The person has not yet opened their link to set a password."),
        ],
        'ask' => __("Which bodies have nobody who can answer things to look into?"),
    ],

    'admin.ai.settings' => [
        'for' => __("The AI assistant that answers “Ask about your body” in every body's activity bubble: on or off, its services and keys, daily limits and usage."),
        'read' => [
            __("The box under the limits says exactly what is sent to the service. Names of people and daybook lines are never sent."),
            __("Services are tried in order: when the first cannot answer, the next one does."),
            __("Usage: questions today and this month, by body and by service, and the last errors."),
        ],
        'do' => [
            __("Switch the assistant on or off, and set the questions a day per person and per body."),
            __("Choose which service to try first, tick the ones to use, and paste a key. A saved key is never shown again, only its ending."),
            __("Click Test beside a service to check its key and model work."),
            __("Click Save. Each change is recorded, but never the key itself."),
        ],
        'words' => [
            __("API key") => __("The service's password for this platform, from Google AI Studio or console.x.ai."),
        ],
        'ask' => __("Why did the assistant fail to answer today?"),
    ],

];
