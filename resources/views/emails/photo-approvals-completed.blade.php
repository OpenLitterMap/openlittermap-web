<x-mail::message>
Hi {{ $name ?: 'there' }},

@if ($newlyTrusted)
We’ve updated your OpenLitterMap account. You’re now a trusted contributor, and we’ve finally approved **{{ $approved === 1 ? 'one' : number_format($approved) }} of your data points**. Thank you for your patience.
@else
We’ve finally approved **{{ $approved === 1 ? 'one' : number_format($approved) }} of your data points**. Thank you for your patience.
@endif

Thank you for supporting OpenLitterMap and helping us train OpenLitterAI. We’re planning to release it to a small group of test users in 2027.

The OpenLitterMap team
</x-mail::message>
