<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Headcount;
use App\Models\Institution;
use App\Models\LicenceBook;
use App\Models\LicenceItem;
use App\Models\LicenceSale;
use App\Support\Licence\LicenceCode;
use App\Support\Licence\LicenceKey;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Licences of the schools that run EduTrust: their lists of codes, what each
 * paid, and the code to send. For the operator alone; a body never sees it.
 */
class LicenceController extends Controller
{
    public function index()
    {
        $schools = Institution::withoutBodyScope()->with('body')->where('system', 'edutrustshsm')->orderBy('name')->get();
        $sales = LicenceSale::whereIn('institution_id', $schools->modelKeys())->orderBy('id')->get()->groupBy('institution_id');

        return view('admin.licences.index', [
            'schools' => $schools, 'books' => LicenceBook::whereIn('institution_id', $schools->modelKeys())->get()->keyBy('institution_id'),
            'standing' => $schools->mapWithKeys(fn ($s) => [$s->id => self::standing($sales->get($s->id, collect()))])->all(),
            'counts' => $schools->mapWithKeys(fn ($s) => [$s->id => self::lastCount($s)])->all(),
            'year' => LicenceSale::yearNow(), 'items' => LicenceItem::orderBy('name')->get(), 'rates' => LicenceItem::rates(),
            'key' => LicenceKey::exists() ? rescue(fn () => LicenceKey::public(), null) : null, 'hasKey' => LicenceKey::exists(),
        ]);
    }

    public function show(Request $request, Institution $institution)
    {
        $this->only($institution);
        $book = LicenceBook::where('institution_id', $institution->id)->first();
        $sales = LicenceSale::with('maker')->where('institution_id', $institution->id)->orderByDesc('id')->get();

        return view('admin.licences.show', [
            'school' => $institution, 'book' => $book, 'sales' => $sales, 'standing' => self::standing($sales), 'count' => self::lastCount($institution),
            'items' => LicenceItem::where('is_active', true)->orderBy('name')->get(), 'rates' => $book?->rates() ?? LicenceItem::rates(),
            'year' => LicenceSale::yearNow(), 'hasKey' => LicenceKey::exists(), 'photo' => $book ? $this->photo($request, $book) : null,
        ]);
    }

    /** The school's list is made once; its prices and the parts sold apart may change after. */
    public function book(Request $request, Institution $institution)
    {
        $this->only($institution);
        $in = $request->validate([
            'rate_primary' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'rate_secondary' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'apart' => ['nullable', 'array'], 'apart.*' => [Rule::in(LicenceCode::ITEMS)],
        ]);
        $book = LicenceBook::where('institution_id', $institution->id)->first();
        $new = $book === null;
        $book ??= LicenceBook::start($institution, $request->user()->id);
        $before = $book->only(['rate_primary', 'rate_secondary', 'apart']);
        $book->update(['rate_primary' => $in['rate_primary'] ?? null, 'rate_secondary' => $in['rate_secondary'] ?? null, 'apart' => array_values($in['apart'] ?? [])]);
        $this->log($new ? 'licence.list_made' : 'licence.list_changed', $institution, $book->only(['rate_primary', 'rate_secondary', 'apart']), $new ? null : $before);

        return redirect()->route('admin.licences.show', $institution)->with('success', $new
            ? __('The list of codes of :name is made. Download the file and load it on the school\'s Licence page, once.', ['name' => $institution->name])
            : __('Saved. The school sees new prices, and what is sold apart, when its file is downloaded and loaded again. Its codes stay the same.'));
    }

    public function file(Request $request, Institution $institution)
    {
        $this->only($institution);
        $book = LicenceBook::with('institution')->where('institution_id', $institution->id)->firstOrFail();
        try {
            $text = $book->file();
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        $this->log('licence.list_downloaded', $institution, ['name' => $institution->name]);

        return response($text, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store',
            'Content-Disposition' => 'attachment; filename="edutrust-licence-'.(Str::slug($institution->name) ?: 'school').'.licence"']);
    }

    /** A year for so many pupils, with what goes beside it. */
    public function sell(Request $request, Institution $institution)
    {
        $this->only($institution);
        $book = LicenceBook::where('institution_id', $institution->id)->firstOrFail();
        $in = $request->validate([
            'year' => ['required', 'integer', 'min:'.$book->first_year, 'max:'.$book->lastYear()], 'part' => ['required', Rule::in(LicenceCode::PARTS)],
            'pupils_primary' => ['required', 'integer', 'min:0', 'max:100000'], 'pupils_secondary' => ['required', 'integer', 'min:0', 'max:100000'],
            'items' => ['nullable', 'array'], 'items.*' => ['integer', Rule::exists('licence_items', 'id')->where('is_active', true)],
            'amount' => ['nullable', 'integer', 'min:0', 'max:9999999999'], 'paid' => ['required', 'integer', 'min:0', 'max:9999999999'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:'.local_today()->toDateString()], 'note' => ['nullable', 'string', 'max:191'],
        ], [], ['pupils_primary' => __('nursery and primary pupils'), 'pupils_secondary' => __('secondary students'), 'paid' => __('amount received'), 'paid_on' => __('date received'), 'year' => __('school year')]);

        $pupils = $in['pupils_primary'] + $in['pupils_secondary'];
        if ($pupils === 0) {
            return back()->withInput()->withErrors(['pupils_primary' => __('Give the number of pupils.')]);
        }
        $rates = $book->rates();
        $lines = array_values(array_filter([
            ['name' => __('Nursery and primary pupils'), 'n' => (int) $in['pupils_primary'], 'price' => $rates['nursery_primary']],
            ['name' => __('Secondary students'), 'n' => (int) $in['pupils_secondary'], 'price' => $rates['secondary']],
        ], fn ($l) => $l['n'] > 0));
        $opens = [LicenceCode::year($in['year'], $in['part'], $size = LicenceCode::sizeFor($pupils))];
        foreach (LicenceItem::whereIn('id', $in['items'] ?? [])->orderBy('name')->get() as $item) {
            $lines[] = ['name' => $item->name, 'n' => $item->per_pupil ? $pupils : 1, 'price' => $item->price];
            if ($item->part) {
                $opens[] = LicenceCode::item($in['year'], $item->part);
            }
        }
        $sale = LicenceSale::create(['institution_id' => $institution->id, 'opens' => array_values(array_unique($opens)), 'size' => $size, 'lines' => $lines, 'made_by' => $request->user()->id,
            // What was agreed, or what the lines come to.
            'amount' => $in['amount'] ?? array_sum(array_map(fn ($l) => $l['n'] * $l['price'], $lines)),
        ] + collect($in)->only(['year', 'part', 'pupils_primary', 'pupils_secondary', 'paid', 'paid_on', 'note'])->all());
        $this->log('licence.code_given', $institution, ['opens' => array_map(LicenceSale::says(...), $sale->opens), 'amount' => $sale->amount, 'paid' => $sale->paid]);

        return redirect()->to(route('admin.licences.show', $institution).'#sale-'.$sale->id)->with('success', __('The code is ready below. Send it to the school.'))->with('sale', $sale->id);
    }

    /** What came in later, or was typed wrongly. */
    public function payment(Request $request, Institution $institution, LicenceSale $sale)
    {
        $this->only($institution);
        abort_unless($sale->institution_id === $institution->id, 404);
        $in = $request->validate(['amount' => ['required', 'integer', 'min:0', 'max:9999999999'], 'paid' => ['required', 'integer', 'min:0', 'max:9999999999'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:'.local_today()->toDateString()], 'note' => ['nullable', 'string', 'max:191']]);
        $before = $sale->only(['amount', 'paid', 'note']);
        $sale->update($in);
        $this->log('licence.payment_changed', $institution, $sale->only(['amount', 'paid', 'note']), $before);

        return redirect()->to(route('admin.licences.show', $institution).'#sale-'.$sale->id)->with('success', __('Saved.'));
    }

    /** For a computer whose clock once ran ahead: the next code that accepts its date again. */
    public function clock(Request $request, Institution $institution)
    {
        $this->only($institution);
        abort_unless(LicenceBook::where('institution_id', $institution->id)->exists(), 404);
        $given = LicenceSale::where('institution_id', $institution->id)->whereNull('year')->count();
        if ($given >= LicenceCode::CLOCKS) {
            return back()->with('error', __('All the clock codes of this school have been given. The code of a school year puts the date right too.'));
        }
        $sale = LicenceSale::create(['institution_id' => $institution->id, 'opens' => [LicenceCode::clock($given)], 'made_by' => $request->user()->id]);
        $this->log('licence.code_given', $institution, ['opens' => [LicenceSale::says($sale->opens[0])]]);

        return redirect()->to(route('admin.licences.show', $institution).'#sale-'.$sale->id)->with('success', __('The code is ready below. The school puts the date right first, then enters it.'))->with('sale', $sale->id);
    }

    // ------------------------------------------------ prices, items, the key

    public function rates(Request $request)
    {
        $in = $request->validate(['rate_primary' => ['required', 'integer', 'min:0', 'max:1000000'], 'rate_secondary' => ['required', 'integer', 'min:0', 'max:1000000']]);
        $before = LicenceItem::rates();
        LicenceItem::setRates($in['rate_primary'], $in['rate_secondary']);
        AuditLog::log('licence.rates_changed', null, null, $before, LicenceItem::rates());

        return redirect()->route('admin.licences.index')->with('success', __('The prices are saved. Codes given before keep what was agreed.'));
    }

    public function item(Request $request, ?LicenceItem $item = null)
    {
        $in = $request->validate(['name' => ['required', 'string', 'max:120'], 'part' => ['nullable', Rule::in(LicenceCode::ITEMS)], 'price' => ['required', 'integer', 'min:0', 'max:99999999'],
            'per_pupil' => ['nullable', 'boolean'], 'is_active' => ['nullable', 'boolean']]);
        $item = LicenceItem::updateOrCreate(['id' => $item?->id], ['name' => $in['name'], 'part' => $in['part'] ?? null, 'price' => $in['price'],
            'per_pupil' => $request->boolean('per_pupil'), 'is_active' => $request->boolean('is_active')]);
        AuditLog::log('licence.item_saved', LicenceItem::class, $item->id, null, $item->only(['name', 'part', 'price', 'per_pupil', 'is_active']));

        return redirect()->to(route('admin.licences.index').'#items')->with('success', __(':name is saved.', ['name' => $item->name]));
    }

    public function key()
    {
        try {
            LicenceKey::make();
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        AuditLog::log('licence.key_made');

        return redirect()->to(route('admin.licences.index').'#key')->with('success', __('The signing key is made. Put its public half into EduTrust before the first list goes to a school.'));
    }

    public function publicKey()
    {
        return response(LicenceKey::public(), 200, ['Content-Type' => 'application/x-pem-file', 'Content-Disposition' => 'attachment; filename="edutrustpay.pem"']);
    }

    // ------------------------------------------------------------------ help

    private function only(Institution $institution): void
    {
        abort_unless($institution->system === 'edutrustshsm', 404);
    }

    private function log(string $what, Institution $institution, ?array $new, ?array $old = null): void
    {
        // Filed under the list, not the school: a body reads what is about its
        // schools, and what a school pays for EduTrust is not its business.
        AuditLog::log($what, LicenceBook::class, LicenceBook::where('institution_id', $institution->id)->value('id'), $old, ['school' => $institution->name] + (array) $new);
    }

    /** Until when the codes given open the school, and for how many. @return array{state: string, until: ?\Illuminate\Support\Carbon, size: ?int, owed: int} */
    private static function standing($sales): array
    {
        $today = local_today();
        $years = $sales->whereNotNull('year');
        $until = $years->map(fn ($s) => LicenceSale::ends($s->year, $s->part))->max();
        $here = $years->filter(fn ($s) => $today->betweenIncluded(\Illuminate\Support\Carbon::create($s->year, 6, 1), LicenceSale::ends($s->year, $s->part)));

        return ['state' => match (true) {
            $until === null => 'none', $here->isNotEmpty() => 'open', $until->gte($today) => 'later', $until->copy()->addDays(30)->gte($today) => 'grace', default => 'over'
        }, 'until' => $until, 'size' => $here->isEmpty() ? null : ($here->contains('size', 0) ? 0 : $here->max('size')), 'owed' => (int) $sales->sum(fn ($s) => max(0, $s->amount - $s->paid))];
    }

    /** What the school's last report said. */
    private static function lastCount(Institution $school): ?Headcount
    {
        return Headcount::withoutBodyScope()->where('institution_id', $school->id)->whereNotNull('pupils')->orderByDesc('period')->first();
    }

    /** Whether the check letters on a photograph belong to its figures; null until they are typed. */
    private function photo(Request $request, LicenceBook $book): ?bool
    {
        if (! $request->filled('letters')) {
            return null;
        }
        $typed = strtr(preg_replace('/[^0-9A-Z]/', '', strtoupper((string) $request->string('letters'))), ['O' => '0', 'I' => '1', 'L' => '1']);

        return hash_equals(LicenceCode::seal(LicenceCode::word($book->secret()), (string) $request->string('day'), $request->integer('p'), $request->integer('s'), $request->integer('u')), $typed);
    }
}
