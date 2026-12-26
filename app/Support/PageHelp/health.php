<?php

// Help for the health pages (App\Support\PageHelp). Plain words for a health service director.
return [

    'body.dashboard|health' => [
        'for' => __('Your first stop each month: who has reported, the service\'s main figures, diseases to report, medicines that ran out, and what to ask about. It opens on last month, the month just ended.'),
        'read' => [
            __('What needs you, in coloured pills: amber for facilities to call about a missing month, red for notifiable diseases and drugs out, violet for things to look into. A green pill means nothing is waiting.'),
            __('The key figures add up only the facilities that reported, and say so: "from 3 of 5 facilities". A missing report is never counted as zero.'),
            __('Under a figure, the change since last month shows only when the same facilities sent both months; otherwise it says why. For deaths, green means fewer and red means more.'),
            __('Reporting: each statistics form with how many facilities sent it (green full, amber part-filled), then whom to call: each facility with a month missing or sent only in part, with the person and phone. In the first five days of a month the month just ended is due, and nobody is late with it.'),
            __('Disease alerts give this month\'s cases and the month before. A drug out this month only is amber; out two months or more running, red.'),
            __('The facilities table: "not sent" means that part did not arrive. Beds used is amber above 100% or below 30%. If you may see the money, insurers owed and cash short appear too.'),
        ],
        'do' => [
            __('Change the month at the top right: ‹ and › step a month, or open the calendar. Every figure on the page follows the month picked.'),
            __('Click Who to call, or any pill, to jump to that part. Call the facilities that have not sent first.'),
            __('Disease alerts and Pharmacy and stock open their own pages for the same month. Once a facility sends its days, the Yesterday band and Day by day appear.'),
            __('Click a facility\'s name, or a disease alert, for everything it sent that month. Under To look into, click a line to read what was seen and what to ask.'),
            __('Print gives the page on paper. The twelve-month chart changes with its tabs: visits, admissions, deliveries or deaths.'),
        ],
        'words' => [
            __('Reported') => __('A facility whose whole month has arrived. One sent before the month ended, while it was still open, with nothing after it, is only in part: it is listed under Who to call, and what it sent is in the figures.'),
            __('Beds used') => __('The nights patients spent in beds over the nights the beds were available.'),
            __('Notifiable disease') => __('A disease the health authorities must be told about, such as measles or cholera. Exact counts, from the facility\'s own records.'),
            __('Not sent') => __('That part of the facility\'s month has not arrived. It is missing, never a zero.'),
        ],
        'ask' => __('Which facilities have not reported last month, and who do I call?'),
    ],

    'body.health.days' => [
        'for' => __('What facilities send for each day once it has ended, to follow patients, diseases and medicines before the month closes. The monthly report stays the official figure.'),
        'read' => [
            __('At the top, how many facilities send their days, each with the days it sent. A facility that does not shows "reports by the month only" in the table.'),
            __('The key figures add up the days sent: visits, admissions, deliveries, deaths, emergencies and disease alerts. A day not sent is left empty, never counted as zero.'),
            __('Notifiable diseases: exact counts by day, week or month, with the total, where and when last seen; below, the latest cases one by one. No patient is named.'),
            __('Essential drugs out of stock at each facility\'s last day sent, with the day each ran out. "Out since before" means it was already out on the first day shown.'),
            __('In the tables, amber means fewer days or facilities sent than expected, and weekend days are shaded. If you may see the money, money in and out appears too.'),
            __('A notice says when the days picked include today: today has not ended, so nothing arrives for it until tomorrow morning.'),
        ],
        'do' => [
            __('Pick the days with the date button at the top right: yesterday, the last 7 days (where it opens), up to 12 months, or days of your own.'),
            __('By day, By week and By month regroup the charts and tables. With many days, the diseases table groups into weeks or months by itself.'),
            __('In its own system opens a hospital\'s own pages for the same dates, in a new tab, where you sign in. If figures differ, its own records are right.'),
            __('Click a facility\'s name for its own page, or Print for the page on paper.'),
            __('If no facility sends its days yet, follow "See what each facility sends" to see which can.'),
        ],
        'words' => [
            __('Days sent') => __('How many of the days picked a facility has sent. In amber, some days are still missing.'),
            __('Reports by the month only') => __('That facility\'s system does not send its days yet. Its figures arrive by the month, on the other pages.'),
            __('Notifiable disease') => __('A disease the health authorities must be told about. Exact counts; weeks run Monday to Sunday.'),
        ],
        'ask' => __('Has any notifiable disease been reported in the last 7 days, and where?'),
    ],

    'body.health.dashboard' => [
        'for' => __('The service in a few large charts, for one month and the year before it: who reported, the patients, births and deaths, the facilities side by side, diagnoses, notifiable diseases and essential drugs. Made to read at a glance and to show in a meeting.'),
        'read' => [
            __('The month at a glance: how many facilities reported, then the main figures with their change since last month and a year\'s trend. Each figure adds up only the facilities that reported, and says so.'),
            __('Who reported: a green square is a facility\'s month that arrived; an amber one (½) was sent before the month ended, so its last days are missing; a grey one has not arrived. It is missing, never a zero. The chart beside it counts the green ones only.'),
            __('The twelve months: one chart per figure. A month nobody reported is left empty.'),
            __('Side by side: the facilities for the month, largest first. A facility that has not reported shows a dash.'),
            __('Diagnoses are added up from each facility\'s ten most common. Notifiable diseases are exact counts; the darker the red, the more cases. A month sent only in part is counted there with what it holds.'),
            __('Essential drugs: how many were out at each facility at the end of each month. ✓ means none was out; a dot means the pharmacy part did not arrive.'),
        ],
        'do' => [
            __('Present (or the P key) shows each part full screen, one at a time, for a meeting. ← and → move between them; Esc ends it.'),
            __('Click a month on any chart to open that month, and a facility to open its month. Rest the pointer on a chart for the exact figures.'),
            __('Change the month at the top right. Print gives the whole page on paper.'),
        ],
        'words' => [
            __('Beds used') => __('The nights patients spent in beds over the nights the beds were available.'),
            __('Not sent') => __('That part of the facility\'s month has not arrived. It is missing, never a zero.'),
        ],
        'ask' => __('What stands out this month across our health facilities, and what should I raise at the meeting?'),
    ],

    'body.health.diseases' => [
        'for' => __('Every notifiable disease the facilities reported, month by month, and where. Use it to see whether a disease is spreading or keeps coming back.'),
        'read' => [
            __('One row per disease, one column per month. A red number is the exact count of cases that month, all facilities together.'),
            __('A dot (·) means no facility reported that disease that month. It is not proof of no cases: check the line at the foot.'),
            __('Facilities counted, at the foot: how many sent figures for the month, out of all, a month sent only in part included. A month a facility did not report is not counted as no cases.'),
            __('Where, under the table: each disease of the last month shown, with the facilities that reported it.'),
        ],
        'do' => [
            __('Pick the months with the button at the top right: the last 12 months (where it opens), this year so far, last quarter, or months of your own.'),
            __('Rest the pointer on a red number to see which facilities reported those cases.'),
            __('Call the facility, and make sure the district has been told as the rules require, whatever this page says.'),
            __('Print gives the table on paper. For a facility\'s diagnoses, open its month from All health facilities.'),
        ],
        'words' => [
            __('Notifiable disease') => __('A disease the health authorities must be told about, such as measles or cholera.'),
            __('Exact counts') => __('Notifiable diseases are counted exactly. Other diagnoses seen fewer than five times show as "fewer than 5".'),
        ],
        'ask' => __('Which notifiable diseases have been rising over the last months, and at which facilities?'),
    ],

    'body.health.pharmacy' => [
        'for' => __('Each facility\'s pharmacy at the end of a month: which essential drugs it had none of, and for how long. Use it to see where supplies need help.'),
        'read' => [
            __('One row per facility. Out of stock lists, in red, the essential drugs it had none left of at month end; "(3 months)" means out three months running.'),
            __('"none" means the pharmacy report arrived with nothing out. "not sent" means its pharmacy figures did not arrive: missing, not zero.'),
            __('Months running are counted back from the month shown. A month the facility did not report breaks the count.'),
            __('If you may see the money: stock value, what expired, what expires within 90 days, and what was lost on stock counts.'),
        ],
        'do' => [
            __('Change the month at the top right. The page opens on last month.'),
            __('Click a facility\'s name for everything it sent that month, pharmacy included.'),
            __('Call the facility about a drug out for months running: ask what was ordered and when it is expected.'),
            __('Print gives the page on paper.'),
        ],
        'words' => [
            __('Out of stock') => __('None left at the end of the month, as the facility\'s own system counted it.'),
            __('Lost on counts') => __('Counted on the shelf for less than the records say.'),
            __('Expiring in 90 days') => __('Still on the shelf: use it or move it before it is lost.'),
        ],
        'ask' => __('Which essential drugs have been out of stock for more than a month, and where?'),
    ],

    'body.institutions.index|health' => [
        'for' => __('The list of your health facilities, which months each has not sent, and whom to call about it. Open one for its own page.'),
        'read' => [
            __('Parts sent, such as 9 / 12: how many parts of the monthly report it sends, of those that apply to it. What health facilities send has the detail.'),
            __('Latest month: the last month whose report arrived. "none yet" means nothing has arrived.'),
            __('Its monthly reports: green "up to date" means the last finished month is in and none before it is missing. Otherwise the months not received are named.'),
            __('In the first five days of a month, the month just finished is due and not yet late.'),
            __('Beside a facility with a month missing: whom to call, and when its computer was last in touch. In touch but not sending is a question about the reports, not about the computer.'),
        ],
        'do' => [
            __('Click a facility\'s name for its own page: its month, its last twelve months, notes, and who to call.'),
            __('Call a facility with a month missing: click its number. If it cannot be put right there, tell the people who run this console.'),
            __('If you may manage facilities, Set up opens a facility\'s settings and Add a health facility enrols a new one.'),
        ],
        'words' => [
            __('Red, amber') => __('Amber: a month is missing. Red: no report has arrived for longer than allowed, five weeks unless set otherwise. A check-in does not count as a report.'),
            __('Parts sent') => __('The blocks of the monthly report it sends, such as Patients or Pharmacy, out of those that apply.'),
            __('Switched off') => __('A facility no longer expected to report. It stays in the list with its history, and is left out of the Overview\'s counts.'),
        ],
        'ask' => __('Which facilities have a month missing, and who do I call?'),
    ],

    'body.institutions.show|health' => [
        'for' => __('One facility\'s own page: how its month went, what to ask about, its last twelve months, your notes, and who to call.'),
        'read' => [
            __('At the top, in words with coloured dots: whether the month\'s report arrived, whether it follows your rules, and whether anything needs looking into. Amber or red needs attention.'),
            __('The tiles: visits with admissions and beds used, deliveries with the caesarean share, deaths with any maternal death in red, notifiable diseases and drugs out.'),
            __('"Doesn\'t send this" in a tile means the month\'s report came without that part: missing, not zero. A red box lists points to check in this report.'),
            __('Twelve months: small lines for visits, admissions, deliveries and deaths. A gap is a month it did not send, not a month of zero.'),
            __('If you may see the money: income less spending, cash at month end, what insurers owe, the account classes, and income less spending month by month.'),
            __('Recently from this facility: Received, Corrected, Refused, Checked in, Gone quiet, Back in touch. A refusal means a report did not get through.'),
        ],
        'do' => [
            __('Change the month at the top right; only months that arrived can be picked. It opens on the latest month received.'),
            __('Patients and activity and Everything sent open the month in full. Boxes you may open also appear: Statistics, Staff list, and with the money, Daybook, Budget sheet and The year so far.'),
            __('Who to call shows its contact: click the phone number or email to reach them. If your role may, add or change them there.'),
            __('If you may write notes, record a visit, call or meeting. Notes are kept with your name and never deleted, so the next person sees what was asked.'),
            __('The links to the facility\'s own system open its pages for the same month; you sign in there. If figures differ, its own records are right.'),
        ],
        'words' => [
            __('Beds used') => __('The nights patients spent in beds over the nights the beds were available.'),
            __('Caesarean') => __('The share of the month\'s deliveries done by caesarean section.'),
            __('Checked in') => __('Its system said it is still connected, without sending a report.'),
            __('Closed, still open') => __('A closed month should not change. An open month may change, and is then sent again; every version is kept.'),
        ],
        'ask' => __('How did this facility\'s month compare with its last twelve months, and what should I ask them?'),
    ],

    'body.institutions.monthly|health' => [
        'for' => __('Everything one facility sent for one month, in full, including the parts it does not send. Open it when a figure on another page needs explaining.'),
        'read' => [
            __('At the top: when it was sent, whether the month is closed or still open, and that it arrived signed and unchanged. A red warning means do not rely on the figures.'),
            __('Patients: visits, admissions, beds used, deaths, deliveries, emergencies, consultations and laboratory tests. Beds used in amber is above 100% or below 30%.'),
            __('Most common diagnoses, by ICD-10 code: one seen fewer than 5 times shows "fewer than 5". Notifiable diseases are exact counts. No patient is named.'),
            __('Pharmacy: the essential drugs out at month end. If you may see the money, also stock value, expired, expiring within 90 days and lost on counts.'),
            __('If you may see the money: insurance claims per insurer, cash and billing controls, income and spending, debts, budget, staff pay and the bank check.'),
            __('A part it does not send says so: missing, not zero. If the month was sent more than once, every version is listed at the foot.'),
        ],
        'do' => [
            __('Step to another month with the picker at the top right; only months that arrived can be picked.'),
            __('Under Notifiable diseases, check that the facility has told the district health service.'),
            __('Read To look into for the month and any points to check, then ask the facility\'s medical director, matron or records keeper.'),
            __('The links to the facility\'s own system open its pages for this month; you sign in there. If figures differ, its own records are right.'),
            __('Print gives the whole month on paper. Technical details, at the top, hold the proof of signing for whoever needs it.'),
        ],
        'words' => [
            __('Fewer than 5') => __('A diagnosis seen fewer than five times in a month shows this way, so nobody can be picked out.'),
            __('Beds used') => __('Nights spent in beds over nights available. In a month still under way, only the nights so far.'),
            __('Refused') => __('If you may see the money: claims the insurer would not pay, usually for missing papers or care it does not cover.'),
            __('Version') => __('When a facility\'s figures for a month change, its system sends the month again. Every version is kept.'),
        ],
        'ask' => __('Is there anything unusual in this facility\'s month: its patients, diagnoses or pharmacy?'),
    ],

    'body.institutions.annual|health' => [
        'for' => __('Only if you may see the money: one facility\'s income and spending added up from the start of its financial year to the month picked, as its accountant reads them.'),
        'read' => [
            __('First, which months arrived. If any are missing, an amber box says so: the totals leave them out, so the real income and spending are likely to be higher than shown.'),
            __('The row of months: green arrived, amber missing, amber with ½ in the totals but not the whole month, dashed still to come. The month picked is ringed.'),
            __('Three figures: income so far, spending so far, and income less spending so far, in red when spending is higher.'),
            __('Income and Spending by account class: this month, earlier months, and the year so far. The class names are the facility\'s own.'),
            __('If the facility sends its report but not its income and spending, the page says so: missing information, not a year of zeroes.'),
        ],
        'do' => [
            __('Pick the month the year runs to at the top right; only months that arrived can be picked.'),
            __('Click a green month, or Everything sent for the month, to open that month in full.'),
            __('At the foot, the daybook (if you may see it) shows what the money actually was; the budget sheet shows budget against spending.'),
            __('Print gives the statement on paper.'),
        ],
        'words' => [
            __('Account class') => __('The groups the facility\'s books use (OHADA): 70 to 79 are income, 60 to 69 spending.'),
            __('Earlier months') => __('The months of the financial year before the one picked. A line under the table names any that are missing.'),
            __('Financial year') => __('The year the facility\'s accounts run on. Its first month is shown under the title.'),
        ],
        'ask' => __('Is this facility spending more than it earns this year, and which months are missing?'),
    ],

    'body.capabilities|health' => [
        'for' => __('Which parts of the monthly report each facility\'s system sends. Wherever another page says "doesn\'t send this", this page is the reason.'),
        'read' => [
            __('One row per facility, with how many parts of the report it sends; one column per part. Parts that apply to none of your facilities are left off.'),
            __('Green "sends": it arrives with the monthly report. Grey "not yet": its system cannot produce it yet. Faded "does not apply": it never will for this kind of facility.'),
            __('Amber "expected, never sent": it was set up to arrive and nothing has. Either its system cannot produce it yet or a setting is wrong.'),
            __('Sent separately: the daybook and budget sheet. Amber "stopped" means nothing recent has arrived; the latest month held is shown.'),
            __('At the foot, What each part is explains every column, such as Patients, Pharmacy, Insurance claims, and Cash and billing controls, and says what cannot be shown for a facility that does not send it.'),
        ],
        'do' => [
            __('Click a facility\'s name for its own page.'),
            __('For "expected, never sent", ask whoever manages the facility\'s connection whether it is the system or the setting.'),
            __('Read a gap as missing information, never zero. It closes by itself once the facility\'s system gains that part.'),
        ],
        'words' => [
            __('Part of the report') => __('One block of the monthly report, such as Patients or Pharmacy, that a facility\'s system can send or not.'),
            __('Doesn\'t send this') => __('That facility\'s system does not report this part. It does not mean zero.'),
            __('Day by day') => __('Each day once it has ended, sent inside the monthly report: patients, notifiable diseases and drugs out.'),
        ],
        'ask' => __('Which facilities do not send their patient or pharmacy figures yet, and why?'),
    ],

    'body.guide|health' => [
        'for' => __('How this console works: what it is, your monthly round, what each page is for, and the words it uses. Come back when a word elsewhere is unclear.'),
        'read' => [
            __('What this console is: each facility\'s system sends its month here by itself, signed. The console never changes a facility\'s records and never names a patient.'),
            __('Your monthly round: the checks to make early each month, in order, starting with who has not reported.'),
            __('What each page is for lists only the pages you may open. Click a name to go there.'),
            __('Words you will see explains terms such as not recorded, fewer than 5, beds used and doesn\'t send this.'),
        ],
        'do' => [
            __('Follow the monthly round early in the month: the RMA is due in DHIS2 by the 5th.'),
            __('When something looks wrong, ask the facility\'s medical director, matron or records keeper. If a facility has stopped sending, tell the people who run this console.'),
        ],
        'words' => [],
        'ask' => __('What should I check first at the start of the month?'),
    ],

    // The rules a health service sets. A health facility has no fee schedule, so every rule here is confirmed by a person.
    'body.compliance.index|health' => [
        'for' => __('The rules you set for your facilities, and whether each one follows them. A person confirms each rule, so this page is as good as the visits and calls behind it.'),
        'read' => [
            __('Three counts at the top: Rules broken (red), Cannot be checked (amber) and Complying (green).'),
            __('The table has one row per facility and one column per rule. Each cell has a label and a short summary of what was found.'),
            __('“does not apply” means the rule is not for that type of facility. “not live yet” means it is still moving to its system.'),
            __('Open follow-ups lists the work still under way, who has it and when it is due. Overdue ones are in red.'),
            __('“Not checked today” names the rules that have not started yet or have ended.'),
        ],
        'do' => [
            __('Click a cell to see that rule at that facility in detail, and to act on it.'),
            __('Click Rules to see every rule, and to write one if your role may set rules.'),
            __('Click a name under Open follow-ups to see the work. You can record how it ended if it was given to you, or if your role may record follow-ups.'),
            __('Print the board with the print button.'),
        ],
        'words' => [
            __('Rule broken') => __('Somebody found that the rule is not being followed.'),
            __('Cannot be checked') => __('Nobody has confirmed the rule yet, or what was confirmed is out of date.'),
            __('Waived') => __('You allowed an exception, with a reason and an end date.'),
            __('Follow-up') => __('A piece of work opened on a rule at one facility, given to a person with a due date, and closed when done.'),
        ],
        'ask' => __('Which facilities are breaking our rules, and what is being done about it?'),
    ],

    'body.compliance.show|health' => [
        'for' => __('One rule at one facility: what was found, who confirmed it, and what is being done about it.'),
        'read' => [
            __('The box at the top gives the result and a summary. If a waiver is in force, it also says what the result would be without it.'),
            __('Confirmed by a person: who confirmed it, what they found, and until when it holds.'),
            __('Follow-up and Waiver show the work opened on this rule here, and any exception allowed.'),
        ],
        'do' => [
            __('Record what you found: followed or not, how you know, and until when. (If your role may record follow-ups.)'),
            __('Open a follow-up: what needs doing, who has it, when it is due. The console shows it to that person until it is closed. You can give it to somebody else or change its date later; each change is kept.'),
            __('Close a follow-up by saying how it ended. The person it was given to can always do this.'),
            __('Grant a waiver with a reason and an end date, or end one early. (If your role may allow exceptions.)'),
        ],
        'words' => [
            __('Waiver') => __('An approved exception, with a reason and an end date. The rule applies again once it ends.'),
        ],
        'ask' => __('Why is this rule broken here, and what should I ask them?'),
    ],

    'body.compliance.regulations.index|health' => [
        'for' => __('Every rule your facilities are expected to follow, in force or retired.'),
        'read' => [
            __('Each rule shows its area, which type it applies to, the dates it starts and ends, and whether it is checked today: “starts on” a date, in force, “ended on” a date, or retired.'),
            __('“A person” means that someone records whether the rule is followed.'),
            __('Retired rules are greyed out. They are kept, because a follow-up or waiver may point at them.'),
        ],
        'do' => [
            __('Click “New rule, confirmed by a person” to write a rule, if your role may set rules.'),
            __('Click Edit to change a rule.'),
            __('Click Copy for next year when a new year begins: the rule is copied, and this one ends the day before the new one starts.'),
            __('Click Retire to take a rule off the board for every facility, or Restore to bring it back.'),
        ],
        'words' => [
            __('In force, retired') => __('In force rules are checked on the Compliance board. Rules that have not started, have ended or are retired are not checked, but are never deleted.'),
        ],
        'ask' => __('Which of our rules have no facility breaking them?'),
    ],

    'body.compliance.regulations.create|health' => [
        'for' => __('Write a new rule for your facilities. A person then records, for each of them, whether it is followed.'),
        'read' => [
            __('The rule: a title, any details, its area, which type of facility it applies to, and the dates it is in force.'),
        ],
        'do' => [
            __('Give the rule a title that says what has to be done and how often, then the date it starts.'),
            __('Click “Put in force”. The message after saving says when checking begins.'),
        ],
        'words' => [
            __('Rule confirmed by a person') => __('Someone records whether the rule is followed, how they know, and until when that holds.'),
        ],
        'ask' => __('How do I write a rule that is easy to confirm on a visit?'),
    ],

    'body.compliance.regulations.next|health' => [
        'for' => __("Make next year's rule from this one, so that nobody has to type it again."),
        'read' => [
            __('The new rule gets the same area, type and details.'),
            __('This rule ends the day before the new one starts, so there is never a day with both. It is kept, with everything recorded on it.'),
            __('Waivers, follow-ups and confirmations stay with this rule. They are not copied.'),
        ],
        'do' => [
            __('Check the name and the date the new rule starts, then click the button to copy it.'),
            __('The new rule opens for editing: change what is different next year, and save.'),
        ],
        'ask' => __('What should I change in a rule when a new year begins?'),
    ],

    'body.compliance.regulations.edit|health' => [
        'for' => __('Change a rule you already have.'),
        'read' => [
            __('The rule: a title, any details, its area, which type of facility it applies to, and the dates it is in force.'),
        ],
        'do' => [
            __('Change the title, the details or the dates, then click Save changes.'),
            __('To stop a rule altogether, retire it on the Rules list.'),
        ],
        'ask' => __('What happens to what was already confirmed if I change this rule?'),
    ],
];
