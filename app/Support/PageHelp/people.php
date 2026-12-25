<?php

// Help for the pages over the people of all the schools: Pupils and staff, All
// staff, and Visits and calls (App\Support\PageHelp). Change the page, change this.

return [

    'body.people.index|schools' => [
        'for' => __("How many pupils and staff the schools have, school by school and together, and what changed. For one month, counted at its end. Nobody is named."),
        'read' => [
            __("Every total says how many schools it is from. The schools that sent no numbers are named under the boxes; they are not counted as having no pupils. A school still being set up is named apart, and counts once it sends."),
            __("A pupil is anyone on the school's roll at the end of the month, counted once, in the class the school gives. University and institute students count as pupils."),
            __("A change is worked out only for schools that sent both months. When a school year begins, pupils are counted again as they enrol, so no change is shown for that month."),
            __("The chart follows the same schools in every month, so a rise in it is more pupils and not one more school reporting. The table beside it also gives the total of all that sent."),
            __("If you may see the money, “Never charged” is pupils enrolled for the year who have no fee against their name."),
            __("“Pupils for each member of staff” uses everybody on the staff list, not teachers alone, and only where a school sent both numbers. It is not a class size."),
        ],
        'do' => [
            __("Change the month at the top right. Choose one deanery or one type of school where that is offered; every figure then covers those alone."),
            __("Under “In order”, put the biggest fall, the most staff or another figure first."),
            __("Click “Classes and departments” on a school to open its classes and its staff by department."),
            __("Click “Download for Excel” for the same figures, with every class and department of every school."),
        ],
        'words' => [
            __("Not sent") => __("The school's report did not carry this number, or no report came. It does not mean none."),
            __("School year") => __("The year the school names in its report, such as 2026/2027. “Since the school year began” counts from the first month it sent for that year."),
        ],
    ],

    'body.people.staff' => [
        'for' => __("One list of everybody on the staff of every facility or school for a month: name, staff number, post, department and where. Use it to find where a person is posted. Never pay. Shown only to roles that may see staff lists."),
        'read' => [
            __("The line at the top says how many names and from how many lists; someone on two lists is counted twice. Those that sent no list are named; their people cannot be found here. One still being set up is named apart, and counts once it sends."),
            __("“Worth checking” marks a name or a staff number that is also on another facility's or school's list for the same month. It is a question to ask, not an accusation: a person can rightly work at two places."),
            __("The same name alone proves little, because two people can share a name. The same number alone can come from two systems that number their staff the same way. Both together say more."),
            __("Names are compared without capitals, accents, titles or the order of the words, because two systems rarely write a person the same way."),
            __("Every opening and download of this list is recorded in Activity."),
        ],
        'do' => [
            __("Search for a name, a staff number, a post or a department. With two words, both must be found."),
            __("Under “Worth checking”, choose to see only the people whose name, number or both are on two lists."),
            __("Click the name of a facility or school to open its own list, where you also see who is new and who is gone."),
            __("Click “Download for Excel” for the people shown, with what is marked. The file names people, so keep it safe."),
        ],
        'words' => [
            __("Post") => __("The job a person holds, as the facility or school names it."),
            __("Not recorded") => __("The facility or school has not filled this in on its own system."),
        ],
    ],

    'body.visits.index' => [
        'for' => __("The visits, calls, meetings and notes written about every facility or school, in one place, and when each was last visited or called."),
        'read' => [
            __("The box at the top says how many have no visit, call or meeting written here in the dates it gives. A visit nobody wrote down is not counted. One still being set up is said apart, and counts once it has sent a report."),
            __("“What was written” lists the notes, newest first, each with its date, its kind and who wrote it."),
            __("“Last contact” lists every facility or school. Those with nothing in these dates come first, the longest waiting at the top, each with the person to call."),
            __("A plain note is listed but does not count as contact."),
        ],
        'do' => [
            __("Click “Write a note on a visit or a call”, choose which facility or school it is about, say what happened and save. It also appears on its own page."),
            __("Choose one facility or school, one writer or one kind to narrow the notes."),
            __("Tap a telephone number to call, then write down what was said."),
        ],
        'words' => [
            __("Contact") => __("A visit, a phone call or a meeting that somebody wrote down here."),
        ],
    ],
];
