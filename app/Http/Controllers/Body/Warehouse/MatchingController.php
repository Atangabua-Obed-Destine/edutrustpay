<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Services\Warehouse\Here;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Which product of each branch is which of the warehouse's list: suggested here, said by a person, remembered. */
class MatchingController extends Controller
{
    private const SHOWN = 100;

    public function index(Request $request, Here $here)
    {
        $branches = $here->owner->branches();
        $branch = $branches->firstWhere('uuid', $request->query('branch')) ?? $branches->first(fn (Institution $b) => $here->owner->list($b) !== null) ?? $branches->first();
        $s = $branch ? $here->catalogue->suggestions($branch) : ['sure' => [], 'maybe' => []];
        $q = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 100) : '';
        $words = array_filter(explode(' ', Str::lower(Str::ascii($q))));
        $has = function (string $text) use ($words) {
            $text = Str::lower(Str::ascii($text));

            return ! array_filter($words, fn ($w) => ! str_contains($text, $w));
        };
        $maybe = array_values(array_filter($s['maybe'], fn ($m) => $has($m['item']->name.' '.$m['item']->sku)));

        return view('body.warehouse.matching', [
            'branches' => $branches, 'branch' => $branch, 'q' => $q,
            'list' => $branch ? $here->owner->list($branch) : null,
            'proposals' => $here->catalogue->proposals(),
            'doubts' => $here->owner->matches()->whereNotNull('doubt')->with(['product', 'institution'])->get(),
            'sure' => $s['sure'],
            'maybe' => array_slice($maybe, 0, self::SHOWN), 'more' => max(0, count($maybe) - self::SHOWN),
            'matched' => ($branch ? $here->owner->matches($branch)->whereNull('doubt')->with('product')->get() : collect())
                ->filter(fn ($m) => $has($m->name.' '.$m->sku.' '.$m->product->name.' '.$m->product->sku))->sortBy(fn ($m) => mb_strtolower($m->product->name))->values(),
            'products' => $here->owner->products()->where('is_active', true)->orderBy('name')->get(['sku', 'name']),
        ]);
    }

    public function confirm(Request $request, Here $here)
    {
        $branch = ProductController::branch($request, $here);
        $chosen = ProductController::chosen($request, $here);
        DB::transaction(function () use ($here, $branch, $chosen) {
            if ($new = array_filter($chosen, fn ($p) => $p === null)) {
                $here->catalogue->import($branch, $new);
            }
            foreach (array_filter($chosen) as $sku => $product) {
                $here->catalogue->confirm($branch, $product, (string) $sku);
            }
        });

        return $this->again($here, $branch, trans_choice('{1}1 product of :branch was matched.|[2,*]:count products of :branch were matched.', count($chosen), ['branch' => $here->owner->shortName($branch)]));
    }

    public function undo(Request $request, Here $here)
    {
        $match = $here->owner->matches()->with('institution')->whereKey((int) $request->input('match'))->firstOrFail();
        $here->catalogue->undo($match);

        return $this->again($here, $match->institution, __('Undone. Goods already on the road keep the code they were sent with.'));
    }

    public function settle(Request $request, Here $here)
    {
        $data = $request->validate(['move' => ['required', 'uuid'], 'line' => ['required', 'integer', 'min:0'], 'yes' => ['required', 'boolean']]);
        $move = collect($here->catalogue->proposals())->pluck('move')->firstWhere('uuid', strtolower($data['move']));
        if ($move) {
            $here->catalogue->settle($move, (int) $data['line'], (bool) $data['yes']);
        }

        return redirect($here->url('matching'))->with('success', $data['yes'] ? __('Matched, and remembered.') : __('Not matched. It will not be asked about this delivery again.'));
    }

    private function again(Here $here, Institution $branch, string $words)
    {
        return redirect($here->url('matching', branch: $branch->uuid))->with('success', $words);
    }
}
