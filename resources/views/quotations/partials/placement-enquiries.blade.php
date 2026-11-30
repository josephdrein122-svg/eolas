@if (is_array($shortlist ?? null))
    @include('quotations.partials.insurer-shortlist')
@else
    <p>No specialist underwriter list is available for this quotation.</p>
@endif
@if (is_array($sourcing ?? null))
    @include('quotations.partials.quotation-sourcing', ['sourcingPart' => 'enquiries'])
@endif
