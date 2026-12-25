{{--
    Questions about money are open and this person's role does not show them.
    Said with their number and nothing else, so that an empty list is not read
    as "all is well". $hidden comes from Finding::hiddenOpenCount().
--}}
<p class="mb-3 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
    {{ trans_choice('{1}1 question about money is open. Your role does not show it.|[2,*]:count questions about money are open. Your role does not show them.', $hidden, ['count' => $hidden]) }}
</p>
