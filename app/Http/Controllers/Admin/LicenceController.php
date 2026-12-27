<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Headcount;
use App\Models\LicenceBook;
use App\Models\LicenceItem;
use App\Models\LicenceSale;
use App\Models\LicenceSchool;
use App\Support\Licence\LicenceCode;
use App\Support\Licence\LicenceKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Licences of the schools that run EduTrust: their lists of codes, what each
 * paid, and the code to send. For the operator alone; a body never sees it.
 * A school needs no body and no connection for it: it may be a name and a
 * telephone number (LicenceSchool).
 */
class LicenceController extends Controller
{
    public function index()
    {
        $schools = LicenceSchool::everyone();

        return view('admin.licences.index', [
            'schools' => $schools, 'standing' => $schools->mapWithKeys(fn ($s) => [$s->uuid => self::standing($s->sales)])->all(),
            'counts' => $schools->mapWithKeys(fn ($s) => [$s->uuid => self::lastCount($s)])->all(),
            'items' => LicenceItem::orderBy('name')->get(), 'rates' => LicenceItem::rates(),
            'key' => LicenceKey::exists() ? rescue(fn () => LicenceKey::public(), null) : null, 'hasKey' => LicenceKey::exists(),
        ]);
    }

    public function show(Request $request, LicenceSchool $school)
    {
        $book = $school->book;
        $sales = $school->sales()->with('maker')->orderByDesc('id')->get();

        return view('admin.licences.show', [
            'school' => $school, 'book' => $book, 'sales' => $sales, 'standing' => self::standing($sales), 'count' => self::lastCount($school),
            'items' => LicenceItem::where('is_active', true)->orderBy('name')->get(), 'rates' => $book?->rates() ?? LicenceItem::rates(),
            'year' => LicenceSale::yearNow(), 'hasKey' => LicenceKey::exists(), 'photo' => $book ? $this->photo($request, $book) : null,
            'enrolled' => self::toJoin($school),
        ]);
    }

    // ----------------------------------------- schools that belong to no body

    /** A school that sends no reports: its name, its town and whom to call. Its list is made at once. */
    public function add(Request $request)
    {
        $school = DB::transaction(function () use ($request) {
            $school = LicenceSchool::create($this->about($request) + ['made_by' => $request->user()->id]);
            LicenceBook::start($school, $request->user()->id);

            return $school;
        });
        $this->log('licence.school_added', $school, $school->only(['name', 'town', 'phone', 'contact', 'levels']));

        return redirect()->route('admin.licences.show', $school)->with('success', __(':name is added, with its list of codes. Load the list on its computer once, then give it a code.', ['name' => $school->name]));
    }

    public function details(Request $request, LicenceSchool $school)
    {
        abort_if(! $school->exists || $school->institution_id, 404);
        $before = $school->only(['name', 'town', 'phone', 'contact', 'levels']);
        $school->update($this->about($request, $school));
        $this->log('licence.school_changed', $school, $school->only(array_keys($before)), $before);

        return redirect()->route('admin.licences.show', $school)->with('success', $before['name'] === $school->name ? __('Saved.')
            : __('Saved. The papers it prints carry the name on its list: download the file and load it again.'));
    }

    /** An independent school was enrolled since, or the wrong one was chosen. Its codes stay the same. */
    public function join(Request $request, LicenceSchool $school)
    {
        abort_unless($school->exists && self::mayJoin($school), 404);
        $in = $request->validate(['institution' => ['nullable', Rule::in(self::toJoin($school)->pluck('uuid')->all())]], [], ['institution' => __('school')]);
        $to = ($in['institution'] ?? null) ? LicenceSchool::enrolled()->where('uuid', $in['institution'])->first() : null;
        $before = ['enrolled as' => $school->institution?->name];
        $school->update(['institution_id' => $to?->id]);
        $this->log('licence.school_joined', $school->unsetRelation('institution'), ['enrolled as' => $to?->name], $before);

        return redirect()->route('admin.licences.show', $school)->with('success', __('Saved. Its codes stay the same.'));
    }

    /** Typed by mistake. A school that was given a code stays. */
    public function remove(LicenceSchool $school)
    {
        abort_if(! $school->exists || $school->institution_id, 404);
        if ($school->sales()->exists()) {
            return back()->with('error', __('This school was given a code, so it stays on the list.'));
        }
        $this->log('licence.school_removed', $school, null, $school->only(['name', 'town', 'phone', 'contact', 'levels']));
        $school->delete();

        return redirect()->route('admin.licences.index')->with('success', __(':name is taken off the list.', ['name' => $school->name]));
    }

    /** The school's list is made once; its prices and the parts sold apart may change after. */
    public function book(Request $request, LicenceSchool $school)
    {
        $in = $request->validate([
            'rate_primary' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'rate_secondary' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'apart' => ['nullable', 'array'], 'apart.*' => [Rule::in(LicenceCode::ITEMS)],
        ]);
        $book = $school->book;
        $new = $book === null;
        $school->exists || $school->fill(['made_by' => $request->user()->id])->save();
        $book ??= LicenceBook::start($school, $request->user()->id);
        $before = $book->only(['rate_primary', 'rate_secondary', 'apart']);
        $book->update(['rate_primary' => $in['rate_primary'] ?? null, 'rate_secondary' => $in['rate_secondary'] ?? null, 'apart' => array_values($in['apart'] ?? [])]);
        $this->log($new ? 'licence.list_made' : 'licence.list_changed', $school, $book->only(['rate_primary', 'rate_secondary', 'apart']), $new ? null : $before);

        return redirect()->route('admin.licences.show', $school)->with('success', $new
            ? __('The list of codes of :name is made. Download the file and load it on the school\'s Licence page, once.', ['name' => $school->called()])
            : __('Saved. The school sees new prices, and what is sold apart, when its file is downloaded and loaded again. Its codes stay the same.'));
    }

    public function file(Request $request, LicenceSchool $school)
    {
        $book = $school->book ?? abort(404);
        try {
            $text = $book->file();
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        $this->log('licence.list_downloaded', $school, ['name' => $school->called()]);

        return response($text, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store',
            'Content-Disposition' => 'attachment; filename="edutrust-licence-'.(Str::slug($school->called()) ?: 'school').'.licence"']);
    }

    /** A year for so many pupils, with what goes beside it. */
    public function sell(Request $request, LicenceSchool $school)
    {
        $book = $school->book ?? abort(404);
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
        $sale = $school->sales()->create(['opens' => array_values(array_unique($opens)), 'size' => $size, 'lines' => $lines, 'made_by' => $request->user()->id,
            // What was agreed, or what the lines come to.
            'amount' => $in['amount'] ?? array_sum(array_map(fn ($l) => $l['n'] * $l['price'], $lines)),
        ] + collect($in)->only(['year', 'part', 'pupils_primary', 'pupils_secondary', 'paid', 'paid_on', 'note'])->all());
        $this->log('licence.code_given', $school, ['opens' => array_map(LicenceSale::says(...), $sale->opens), 'amount' => $sale->amount, 'paid' => $sale->paid]);

        return redirect()->to(route('admin.licences.show', $school).'#sale-'.$sale->id)->with('success', __('The code is ready below. Send it to the school.'))->with('sale', $sale->id);
    }

    /** What came in later, or was typed wrongly. */
    public function payment(Request $request, LicenceSchool $school, LicenceSale $sale)
    {
        abort_unless($sale->licence_school_id === $school->id, 404);
        $in = $request->validate(['amount' => ['required', 'integer', 'min:0', 'max:9999999999'], 'paid' => ['required', 'integer', 'min:0', 'max:9999999999'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:'.local_today()->toDateString()], 'note' => ['nullable', 'string', 'max:191']]);
        $before = $sale->only(['amount', 'paid', 'note']);
        $sale->update($in);
        $this->log('licence.payment_changed', $school, $sale->only(['amount', 'paid', 'note']), $before);

        return redirect()->to(route('admin.licences.show', $school).'#sale-'.$sale->id)->with('success', __('Saved.'));
    }

    /** For a computer whose clock once ran ahead: the next code that accepts its date again. */
    public function clock(Request $request, LicenceSchool $school)
    {
        abort_unless($school->book, 404);
        $given = $school->sales()->whereNull('year')->count();
        if ($given >= LicenceCode::CLOCKS) {
            return back()->with('error', __('All the clock codes of this school have been given. The code of a school year puts the date right too.'));
        }
        $sale = $school->sales()->create(['opens' => [LicenceCode::clock($given)], 'made_by' => $request->user()->id]);
        $this->log('licence.code_given', $school, ['opens' => [LicenceSale::says($sale->opens[0])]]);

        return redirect()->to(route('admin.licences.show', $school).'#sale-'.$sale->id)->with('success', __('The code is ready below. The school puts the date right first, then enters it.'))->with('sale', $sale->id);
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

    /** Told apart by its town, as people do. */
    private function about(Request $request, ?LicenceSchool $school = null): array
    {
        $in = $request->validate([
            'school' => ['required', 'string', 'max:191'], 'town' => ['nullable', 'string', 'max:100'], 'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+() .\/-]{8,}$/'],
            'contact' => ['nullable', 'string', 'max:150'], 'levels' => ['required', Rule::in(LicenceSchool::LEVELS)],
        ], ['phone.regex' => __('Give one telephone number, in figures.')], ['school' => __('name of the school'), 'phone' => __('telephone'), 'levels' => __('levels')]);
        [$name, $town] = [Str::squish($in['school']), Str::squish((string) ($in['town'] ?? '')) ?: null];
        if ($twin = LicenceSchool::twin($name, $town, $school)) {
            throw ValidationException::withMessages(['school' => __(':twin is on the list already. If this is another school, give the town of each.', ['twin' => $twin])]);
        }

        return ['name' => $name, 'town' => $town, 'phone' => $in['phone'] ?? null, 'contact' => $in['contact'] ?? null, 'levels' => $in['levels']];
    }

    /** An enrolled school keeps its own row; only one added here by name can be joined to another. */
    private static function mayJoin(LicenceSchool $school): bool
    {
        return $school->exists && (! $school->institution_id || $school->uuid !== $school->institution?->uuid);
    }

    /** The enrolled schools this one may turn out to be: those without a licence of their own, and the one chosen now. */
    private static function toJoin(LicenceSchool $school)
    {
        return ! self::mayJoin($school) ? collect() : LicenceSchool::enrolled()->with('body')->orderBy('name')
            ->whereNotIn('id', LicenceSchool::whereNotNull('institution_id')->whereKeyNot($school->id)->select('institution_id'))->get();
    }

    private function log(string $what, LicenceSchool $school, ?array $new, ?array $old = null): void
    {
        // Filed under the list, not the school: a body reads what is about its
        // schools, and what a school pays for EduTrust is not its business.
        AuditLog::log($what, LicenceBook::class, $school->book()->value('id'), $old, ['school' => $school->called()] + (array) $new);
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
    private static function lastCount(LicenceSchool $school): ?Headcount
    {
        return ! $school->institution_id ? null : Headcount::withoutBodyScope()->where('institution_id', $school->institution_id)->whereNotNull('pupils')->orderByDesc('period')->first();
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
