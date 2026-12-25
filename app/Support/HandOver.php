<?php

namespace App\Support;

use App\Models\Institution;

/**
 * What to do at the institution once it has its connection key, in order.
 *
 * "Test connection" used to be the last thing the sheet said, and a school that
 * stopped there passed the test and then sent nothing: sending was not ticked,
 * its nightly job was not running, or its past months were never sent. The
 * commands are those of docs/operations.md; the names of pages and buttons are
 * those each system shows.
 */
final class HandOver
{
    /**
     * @return list<object{title: string, text: string, commands: list<array{0: string, 1: string}>, note: ?string}>
     */
    public static function steps(Institution $institution): array
    {
        $words = institution_words_for($institution->type);

        return $institution->system === 'posinnova' ? self::posinnova($institution, $words) : self::schoolSystem($institution, $words);
    }

    /** edutrustshsm and paxhitestbed: the same page, the same commands. */
    private static function schoolSystem(Institution $institution, array $words): array
    {
        $tick = $institution->system === 'paxhitestbed' ? 'Send reports for this institution' : 'Send reports for this branch';
        $isSchool = InstitutionType::isSchool($institution->type);

        return [
            self::step(__('Connect it, and switch sending on'),
                __('In its own system open “EdutrustPay Reporting” and enter the four values. Tick “:tick” and save: without that tick it sends nothing, even when the test succeeds. Then click “Test connection”.', ['tick' => $tick])),
            self::step(__('Make sure its nightly job runs'),
                __('The system sends by itself every night, but only while its scheduler runs. The same page says so beside “Automatic sending”: it must say “Running”. If it does not, whoever looks after the computer sets it up once, in one of these ways.'),
                array_values(array_filter([
                    [__('Online, or on Linux: this line in cron'), '* * * * * cd '.__('/path/to/its/system').' && php artisan schedule:run >> /dev/null 2>&1'],
                    [__('On Windows: Task Scheduler, every minute, in the folder of its system'), 'php artisan schedule:run'],
                    // Written out whole: Windows runs no script from its name alone, and blocks scripts unless told.
                    $isSchool ? [__('On Windows, for the reporting alone: the script in this console\'s own files. Put in the two folders as they are on that computer.'), 'powershell -ExecutionPolicy Bypass -File "'.__('C:\path\to\edutrustpay').'\scripts\windows\install-tasks.ps1" -Schools "'.__('C:\path\to\its\system').'"'] : null,
                ])),
                $isSchool
                    ? __('“schedule:run” starts everything the school has scheduled, fee reminders to parents and late-fee fines included. Turn it on only when the school is really live. Until then use the script, which runs the reporting alone. With the script, an older version of its system goes on saying “Not set up on this computer” although it sends. Then look at this console: on the set-up page of :name, “Last check-in” must be less than a day old.', ['name' => $institution->name])
                    : __('“schedule:run” starts everything its system has scheduled, not the reporting alone.')),
            self::step(__('Send the past months, once'),
                __('The nightly job looks at the last three months only. For the months before, run these once in the folder of its system. 12 is the number of months; a month that is here already and has not changed is not sent again.'),
                [
                    [__('Monthly reports'), 'php artisan edutrustpay:report --months=12 --send'],
                    [__('Daybooks'), 'php artisan edutrustpay:daybook --months=12 --send'],
                    [__('Budget sheets'), 'php artisan edutrustpay:budget-sheet --months=12 --send'],
                ]),
            self::arrives($institution, $words),
        ];
    }

    /**
     * PosInnova: one page, one command for all three. It names the page and the
     * box by whom it reports to: "Diocesan console" at a hospital, "Owner's
     * console" at a shop (edutrustpay.shop_title and shop_enabled there).
     */
    private static function posinnova(Institution $institution, array $words): array
    {
        $shop = $institution->type === InstitutionType::BUSINESS;

        return [
            self::step(__('Connect it, and switch sending on'),
                __('In its own system open “:page” and enter the four values. Tick “:tick” and save: without that tick it sends nothing, even when the test succeeds. Then click “Test the connection”.', [
                    'page' => $shop ? 'Owner\'s console' : 'Diocesan console',
                    'tick' => $shop ? 'Send this shop\'s figures' : 'Send monthly reports',
                ])),
            self::step(__('Make sure its nightly job runs'),
                __('The system sends by itself, but only while its scheduler runs. The same page says so beside “Automatic sending”: it must say “Running”. If it does not, ask whoever looks after the system to start it.')),
            $shop
                ? self::step(__('Send what came before, once'),
                    __('Whoever looks after the system runs this once: the last 31 days, the stock list and the months before.'),
                    [[__('Days and stock'), 'php artisan edutrustpay:trade --now']])
                : self::step(__('Send the past months, once'),
                    __('The nightly job looks at the last three months only. For the months before, whoever looks after the system runs this once. 12 is the number of months; a month that is here already and has not changed is not sent again.'),
                    [[__('Monthly reports, daybooks and budget sheets'), 'php artisan edutrustpay:report --months=12 --send']]),
            self::arrives($institution, $words),
        ];
    }

    private static function arrives(Institution $institution, array $words): object
    {
        return self::step(__('See it arrive'),
            __('On this console, on the set-up page of :name, the list “Getting started” ticks itself as each part comes in. If nothing has come by the next morning, go back to the second step.', ['name' => $institution->name] + $words));
    }

    /** @param  list<array{0: string, 1: string}>  $commands  what it is for, and what to type */
    private static function step(string $title, string $text, array $commands = [], ?string $note = null): object
    {
        return (object) compact('title', 'text', 'commands', 'note');
    }
}
