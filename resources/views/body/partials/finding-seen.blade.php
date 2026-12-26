{{-- What this page shows of each question: an answer covers that, and nothing that comes in meanwhile. --}}
@foreach (collect([$finding])->concat($otherMonths) as $shown)
    <input type="hidden" name="seen[{{ $shown->getKey() }}]" value="{{ $shown->asSeen() }}">
@endforeach
