{{-- Whatever is folded away and marked data-print-open is opened for printing, and folded again after it: paper cannot be clicked. --}}
@once
    <script>
        window.addEventListener('beforeprint', () => document.querySelectorAll('details[data-print-open]:not([open])').forEach((fold) => { fold.open = true; fold.dataset.folded = '1'; }));
        window.addEventListener('afterprint', () => document.querySelectorAll('details[data-folded]').forEach((fold) => { fold.open = false; delete fold.dataset.folded; }));
    </script>
@endonce
