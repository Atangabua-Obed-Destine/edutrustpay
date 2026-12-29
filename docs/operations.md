# Running EdutrustPay

Installing the console on a new server is covered in the README: clone, `composer install --no-dev`, `php artisan edutrustpay:install`.

Nothing on this platform works unattended unless these jobs are running. Pages
keep loading when they stop, and figures quietly stop changing, so the operator's
**System health** panel at `/admin` shows when they have stopped.

## The console (VPS)

Two things must always run:

```
# cron
* * * * * cd /path/to/console && php artisan schedule:run >> /dev/null 2>&1
```

The scheduler runs the queue worker and the daily silence check, so cron alone is
enough. For faster processing, run `php artisan queue:work` under Supervisor and
remove the `queue:work` line from `routes/console.php`.

Also needed: PHP-FPM behind HTTPS, MySQL with backups, and `APP_KEY` backed up
**separately** from the database. Together they decrypt every school's API secret.

## A school

A school's machine sends its own reports, so it needs its own jobs. Reporting never
uses the cloudflared tunnel. The tunnel is only for browser links into the school.

1. The body adds the school under **All institutions** and issues a key.
2. On the school's **EdutrustPay Reporting** settings page, enter the four values
   shown, tick **Send reports**, save and click **Test connection**.
3. File its history: `php artisan edutrustpay:report --months=12 --send`, then `php artisan edutrustpay:daybook --months=12 --send` and `php artisan edutrustpay:budget-sheet --months=12 --send`
4. Make sure its jobs run:
   - **Linux:** the usual `schedule:run` cron line.
   - **Windows:** Task Scheduler running `schedule:run`, or for reporting alone, this
     whole line, with the two folders as they are on that computer:
     `powershell -ExecutionPolicy Bypass -File "C:\path\to\edutrustpay\scripts\windows\install-tasks.ps1" -Schools "C:\path\to\its\system"`.
     It stops with "No school system in ..." when the folder is not a school's system.

   The settings page of step 2 says **Running** beside **Automatic sending** once they
   run. With `install-tasks.ps1`, an older version of the school's system goes on saying
   **Not set up on this computer** although it sends: it only watches `schedule:run`.
   Look at the console instead. **Last check-in** on the school's set-up page must be
   less than a day old.
5. Check it. The two school systems do this differently:
   - **edutrustshsm:** on the settings page of step 2, click **Test connection**, then
     **Send reports now**. For the figures without sending anything, run
     `php artisan edutrustpay:report --months=1 --dry-run`.
   - **paxhitestbed:** `php artisan edutrustpay:doctor`. It checks the key, the
     connection and every part of the report. edutrustshsm has no such command.

   Either way the console's set-up page for the school ticks off each part as it
   arrives, and the school's page shows the month as received.

The sheet the console shows with a new key (**Print this sheet**) says steps 2 to 4
for the school's own system. Keep the two the same (`app/Support/HandOver.php`).

**`schedule:run` runs everything the school has scheduled**, including fee reminders
to parents and late-fee fines. Turn it on only when the school is really live. A test
copy should use `install-tasks.ps1`, which runs the EdutrustPay commands alone.

`install-tasks.ps1` looks at the school's own system and adds `--to-date`, which also
sends the month in progress, only where the command has it. **Run it again** after
updating a school's system, and on every machine set up with it before 25 December 2026:
until then those schools send a month only once it has ended.

A school's machine is often switched off at night, and the missed task then runs just
after it is switched on, sometimes before the database is up. So a daily task that fails
is tried again every 15 minutes, three times, and the school's daily tasks run a second
time between 12:30 and 13:15. Nothing is sent twice: an unchanged month is passed over.
What each run said is in the school's `storage\logs\scheduled-tasks.log`.

| Command | How often | What it does |
|---|---|---|
| `edutrustpay:report --months=3 --to-date` | Daily | Files new months and refiles any that changed |
| `edutrustpay:daybook --months=3 --to-date` | Daily | Files each month's daybook, and refiles any that changed. These lines name people |
| `edutrustpay:budget-sheet --months=3 --to-date` | Daily | Files the budget sheet at the end of each month |
| `edutrustpay:flush` | Hourly | Delivers what is waiting, and retries |
| `edutrustpay:heartbeat` | Daily | Tells the console the school is alive |

`--to-date` adds the month in progress, marked as still open and sent again as it changes.
edutrustshsm has it. paxhitestbed has it from its next version on: before that, leave it
out there, because the command would stop with "The `--to-date` option does not exist"
and send nothing. `php artisan edutrustpay:report --help` lists it where it exists.

## An owner's warehouse

A place of a business that only sends goods to its shops (contract 1.12). Under
**Edit** on its set-up page, or when it is added, **Branch or warehouse** says which
it is. Only the console decides: what the place's own system calls itself is compared,
and a difference shows under **To look into**.

- A warehouse is in no comparison of sales, comes first in the advice on stock, and
  its system may read how many of each product every shop holds and sells
  (`GET /api/v1/sister-stock`), never an amount. **Stop sharing** on the stock page
  ends that too.
- The right **Order goods to be sent from one place to another** (`goods.order`) is
  the body administrator's; give it to another role under **Roles**. An order reaches
  the sender's system as a request with `origin` "owner". The console changes no stock.
- Shops may stay on contract 1.11. They read an order as a request of the shop it goes to.

## Licences

EduTrust (edutrustshsm) works for one school year at a time, on a code made here under
**Licences**. Once, on the live console: press **Make the signing key**, download its public
half and put it into EduTrust as `resources/licence/edutrustpay.pem`. Every school gets it with its
next update. The private half is encrypted in this database with `APP_KEY`: if either is
lost, a new key has to be made and every school's list loaded again.

A school needs no body here and no connection: **Add a school** on that page takes its name,
town and telephone. The schools that are enrolled are on the page already. If an independent
school is enrolled later, choose it on the school's licence page: its codes stay the same.

For each school: download its list of codes and load it on the school's **Licence** page,
once. After that a code read out over the phone is enough, every year.

Never put the public half of a test copy's key into EduTrust: whoever holds that copy
could then make codes for every school.

## Running the tests

`php artisan test` refuses to run while the config is cached, because a cached config
would point the tests at the real database. Run `php artisan config:clear` first.
