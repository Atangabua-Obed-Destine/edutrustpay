<?php

namespace Tests\Concerns;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\User;
use App\Simulator\PushClient;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Daybook;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * A school with receipts, books and a daybook of its own, which files its months
 * as a real one does: built from the books as they stand, sent again only when
 * the contract says so, and through the signed API.
 */
class SchoolBooks
{
    /** @var list<object{date: string, amount: int, how: string}>  fees received */
    public array $receipts = [];

    /** @var list<object{date: string, amount: int, account: string, n: int}>  entries in the ledger */
    public array $entries = [];

    /** @var list<object{date: string, amount: int, heading: string}>  spending of a school that keeps no ledger */
    public array $spent = [];

    /** @var array<string, array{0: int, 1: int}>  month => the balance on the statement, and in the books that day */
    public array $bank = [];

    /** @var array<string, array<string, mixed>>  month => its report as last delivered */
    public array $filed = [];

    /** @var array<string, array<string, mixed>>  the same of its daybook */
    public array $daybooks = [];

    /** @var array<string, array<int, array>>  month => version => what the books said of it then, whatever the console makes of it */
    public array $truth = [];

    /** @var array<string, array<int, list<array>>>  the same of the money of the month in its daybook */
    public array $money = [];

    /** @var array{credential: InstitutionCredential, secret: string} */
    private array $key;

    public function __construct(public Institution $school, public bool $ledger = true, public bool $daybook = false, public int $billed = 4000000)
    {
        $this->key = InstitutionCredential::issue($school, 'Test');
    }

    /** Fees of 100 000 in cash and 50 000 through the bank each month, and 80 000 spent. */
    public function ordinary(array $months): self
    {
        foreach ($months as $month) {
            $this->pay("$month-05", 100000);
            $this->pay("$month-12", 50000, 'bank');
            $this->spend("$month-25", 80000);
        }

        return $this;
    }

    /** @param  string|null  $booked  the day its entry in the ledger is dated, when that is another one */
    public function pay(string $date, int $amount, string $how = 'cash', ?string $booked = null): object
    {
        if ($this->ledger) {
            $this->enter($booked ?? $date, $amount, '70');
        }

        return $this->receipts[] = (object) compact('date', 'amount', 'how');
    }

    public function spend(string $date, int $amount, string $heading = 'Repairs'): object
    {
        return $this->ledger ? $this->enter($date, -$amount, '61') : $this->spent[] = (object) compact('date', 'amount', 'heading');
    }

    public function enter(string $date, int $amount, string $account): object
    {
        return $this->entries[] = (object) ['date' => $date, 'amount' => $amount, 'account' => $account, 'n' => count($this->entries) + 1];
    }

    /** The report of a month, from the books as they stand now. */
    public function report(string $month): array
    {
        $money = fn (int $amount) => Money::of($amount.'.00');
        $until = array_filter($this->receipts, fn ($r) => substr($r->date, 0, 7) <= $month);
        $collected = array_sum(array_column($until, 'amount'));
        $cash = array_sum(array_map(fn ($r) => $r->how === 'cash' ? $r->amount : 0, $until));

        $report = PayloadBuilder::for($this->school->uuid, $month)->status('final')->sequence(($this->filed[$month]['sequence'] ?? 0) + 1)
            ->generatedAt(now()->toIso8601ZuluString())->currency('XAF')
            ->enrolment(120, $money($this->billed), $money($collected), number_format(min(1, $collected / $this->billed), 4, '.', ''), $collected > 0 ? number_format($cash / $collected, 4, '.', '') : '0');

        if ($this->ledger) {
            $of = array_filter($this->entries, fn ($e) => substr($e->date, 0, 7) === $month);
            $sum = fn (string $class) => array_sum(array_map(fn ($e) => $e->account[0] === $class ? abs($e->amount) * ($e->amount < 0 xor $class === '6' ? -1 : 1) : 0, $of));
            $moved = array_sum(array_column($of, 'amount'));
            $before = array_sum(array_map(fn ($e) => substr($e->date, 0, 7) < $month ? $e->amount : 0, $this->entries));
            $turnover = $money(array_sum(array_map(fn ($e) => abs($e->amount), $of)));

            $report->ledger(['70' => $money($sum('7'))], ['61' => $money($sum('6'))], $money($sum('7') - $sum('6')),
                ['opening' => $money($before), 'movement' => $money($moved), 'closing' => $money($before + $moved)],
                ['total_debits' => $turnover, 'total_credits' => $turnover, 'journal_entry_count' => count($of), 'unposted_count' => 0])
                ->integrity('sha256:'.hash('sha256', json_encode(array_map(fn ($e) => [$e->n, $e->date, $e->account, $e->amount], array_values($of)))), 1, 0, 0);
        }

        if (isset($this->bank[$month])) {
            $report->bankRecon($money($this->bank[$month][0]), $money($this->bank[$month][1]), '521 STATEMENT '.$month);
        }

        $this->truth[$month][($this->filed[$month]['sequence'] ?? 0) + 1] = [$collected, $cash, $this->bank[$month] ?? null,
            array_values(array_map(fn ($e) => (array) $e, array_filter($this->entries, fn ($e) => substr($e->date, 0, 7) === $month))),
            $this->ledger ? array_sum(array_map(fn ($e) => substr($e->date, 0, 7) < $month ? $e->amount : 0, $this->entries)) : null];

        return $report->build();
    }

    /** The daybook of a month: every receipt and payment, by its own date. */
    public function daybookOf(string $month): array
    {
        $line = fn (object $one, int $n, array $more) => $more + ['date' => $one->date, 'ref' => 'N-'.$n, 'description' => 'Entry '.$n, 'party' => null, 'amount' => Money::of($one->amount.'.00')];
        $in = array_filter($this->receipts, fn ($r) => substr($r->date, 0, 7) === $month && $r->amount !== 0);
        $out = array_filter($this->spent, fn ($s) => substr($s->date, 0, 7) === $month && $s->amount !== 0);
        $money = array_map(fn ($one) => (array) $one, [...array_values($in), ...array_values($out)]);
        sort($money);
        $this->money[$month][($this->daybooks[$month]['sequence'] ?? 0) + 1] = $money;

        return Daybook::build($this->school->uuid, $month, ($this->daybooks[$month]['sequence'] ?? 0) + 1, now()->toIso8601ZuluString(), 'XAF', [
            ...array_map(fn ($r, $n) => $line($r, $n, ['heading' => 'Tuition', 'kind' => 'fee', 'direction' => 'in', 'method' => $r->how, 'source_id' => 'fee:'.$n]), $in, array_keys($in)),
            ...array_map(fn ($s, $n) => $line($s, $n, ['heading' => $s->heading, 'kind' => 'expense', 'direction' => 'out', 'method' => 'cash', 'source_id' => 'exp:'.$n]), $out, array_keys($out)),
        ]);
    }

    /**
     * Files the months that must go again, in the order given.
     *
     * @return list<string>  those that went
     */
    public function send(array $months, bool $all = false): array
    {
        $went = [];

        foreach ($months as $month) {
            $report = $this->report($month);

            if ($all || ! isset($this->filed[$month]) || Fingerprint::needsRefiling(Canonical::encode($this->filed[$month]), $report)) {
                $this->deliver($report);
                $went[] = $month;
            }

            if ($this->daybook) {
                $this->sendDaybook($month);
            }
        }

        return $went;
    }

    /** One report as it was built, now or earlier. */
    public function deliver(array $report): void
    {
        $answer = (new PushClient($this->key['credential'], $this->key['secret']))->pushReport($report);

        if ($answer['status'] !== 202) {
            throw new RuntimeException('Refused: '.json_encode($answer));
        }

        $this->filed[$report['period']] = $report;
    }

    public function sendDaybook(string $month): void
    {
        $daybook = $this->daybookOf($month);

        if (isset($this->daybooks[$month]) && ! Daybook::changed(Canonical::encode($this->daybooks[$month]), Canonical::decode(Canonical::encode($daybook)))) {
            return;
        }

        $this->deliverDaybook($daybook);
    }

    public function deliverDaybook(array $daybook): void
    {
        $json = Canonical::encode($daybook);
        $at = gmdate('Y-m-d\TH:i:s\Z'); // The console checks it against the real clock.
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        foreach ([Sig::KEY_HEADER => $this->key['credential']->key_id, Sig::TIMESTAMP_HEADER => $at, Sig::SIGNATURE_HEADER => Signer::signRaw($json, $at, $this->key['secret'])] as $name => $value) {
            $server['HTTP_'.str_replace('-', '_', strtoupper($name))] = $value;
        }

        $answer = app(Kernel::class)->handle(Request::create('/api/v1/daybook', 'POST', [], [], [], $server, $json));

        if ($answer->getStatusCode() !== 202) {
            throw new RuntimeException('Refused: '.$answer->getContent());
        }

        $this->daybooks[$daybook['period']] = $daybook;
    }

    /** @return Collection<int, Finding>  about months that changed, the first month first */
    public function questions(): Collection
    {
        return Finding::withoutBodyScope()->where('institution_id', $this->school->id)->where('rule', 'final_restated')->orderBy('period')->get();
    }

    /** @return Collection<int, Finding>  about daybooks that changed */
    public function daybookQuestions(): Collection
    {
        return Finding::withoutBodyScope()->where('institution_id', $this->school->id)->where('rule', 'daybook_changed')->orderBy('period')->get();
    }

    /** @return Collection<int, Finding> */
    public function open(): Collection
    {
        return $this->questions()->filter(fn (Finding $q) => $q->isOpen())->values();
    }

    public function answer(string $month, string $rule, User $by): void
    {
        $this->open()->where('rule', $rule)->where('period', $month)->sole()->resolve(Finding::EXPLAINED, $by, 'Explained by telephone.');
    }
}
