<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\WarehouseEntry;
use App\Services\Warehouse\Here;
use App\Support\Excel\Workbook;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Everything that ever came in or went out. */
class HistoryController extends Controller
{
    /** As many as an Excel file can be made of in one go. */
    private const MOST = 20000;

    public function index(Request $request, Here $here)
    {
        $list = $this->list($request, $here);

        return view('body.warehouse.history', [
            'entries' => (clone $list)->with(['product', 'move.from', 'move.to', 'purchaseLine.purchase', 'stockCount'])->orderByDesc('id')->paginate(100)->withQueryString(),
            'asked' => $this->asked($request),
            'sums' => (clone $list)->toBase()->selectRaw('kind, count(*) as n, sum(value) as value')->groupBy('kind')->get()->keyBy('kind'),
        ]);
    }

    public function export(Request $request, Here $here)
    {
        $costs = $here->costs();
        $list = $this->list($request, $here);
        $all = (clone $list)->count();
        $entries = $list->with(['product', 'move.from', 'move.to', 'purchaseLine.purchase'])->orderByDesc('id')->limit(self::MOST)->get();
        [$kinds, $reasons] = [WarehouseEntry::kinds(), WarehouseEntry::reasons()];
        $title = __('Everything in and out');
        $book = new Workbook($title.' · '.$here->name(), $title);
        $book->about($title, __('Every change of what :warehouse holds, the last first.', ['warehouse' => $here->name()]), [__('Warehouse') => $here->warehouse->name, __('Lines') => count_text($entries->count())],
            array_values(array_filter([__('A quantity below zero went out.'), $costs ? __('Values in FCFA, at cost.') : null, $all > self::MOST ? __('Only the last :n lines are here, of :all. Choose fewer days for the others.', ['n' => count_text(self::MOST), 'all' => count_text($all)]) : null])), [$title => __('One line per change')]);
        $s = $book->sheet($title);
        $s->widths([18, 14, 16, 36, 26, 26, 14, 14, ...($costs ? [16, 16] : []), 22, 34]);
        $s->heading($title.' · '.$here->name(), local_time(now()), $costs ? 12 : 10);
        $s->header([__('Written on'), __('For the day'), __('Code'), __('Product'), __('What'), __('Branch or supplier'), __('Quantity'), __('Held after'), ...($costs ? [__('Value'), __('Value held after')] : []), __('By'), __('Note')]);
        foreach ($entries as $e) {
            $other = $e->move ? $here->owner->shortName($e->move->from_institution_id === $here->warehouse->id ? $e->move->to : $e->move->from) : ($costs || $here->may('purchase') ? $e->purchaseLine?->purchase?->supplier?->name : null);
            $s->row([local_time($e->created_at, 'Y-m-d H:i'), $e->happened_on?->format('Y-m-d'), $e->product->sku, $e->product->name, $kinds[$e->kind].($e->reason ? ' · '.($reasons[$e->reason] ?? $e->reason) : ''), $other,
                Workbook::num($e->qty), Workbook::num($e->qty_after), ...($costs ? [Workbook::num($e->value), Workbook::num($e->value_after)] : []), $e->user_name, $e->note]);
        }
        $s->printSetup();

        return $book->download(Workbook::filename($title, $here->name(), local_today()->toDateString()));
    }

    /** @return array<string, string> */
    private function asked(Request $request): array
    {
        $asked = array_filter($request->only(['kind', 'from', 'to', 'q']), fn ($v) => is_string($v) && trim($v) !== '');
        foreach (['from', 'to'] as $k) {
            if (isset($asked[$k]) && ! preg_match('/^2\d{3}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $asked[$k])) {
                unset($asked[$k]);
            }
        }

        return $asked;
    }

    /** @return Builder<WarehouseEntry> */
    private function list(Request $request, Here $here): Builder
    {
        $asked = $this->asked($request);
        $day = fn (string $k) => CarbonImmutable::parse($asked[$k], 'Africa/Douala')->startOfDay();
        $like = '%'.addcslashes(trim($asked['q'] ?? ''), '%_\\').'%';

        return $here->entries()
            ->when(isset($asked['kind']) && isset(WarehouseEntry::kinds()[$asked['kind']]), fn ($q) => $q->where('kind', $asked['kind']))
            ->when(isset($asked['from']), fn ($q) => $q->where('created_at', '>=', $day('from')->utc()))
            ->when(isset($asked['to']), fn ($q) => $q->where('created_at', '<', $day('to')->addDay()->utc()))
            ->when(isset($asked['q']), fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', $like)->orWhere('sku', 'like', $like)));
    }
}
