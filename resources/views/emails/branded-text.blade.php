{!! $text !!}
@if ($button)

{!! $button[0] !!}: {!! $button[1] !!}
@endif

--
{!! $why !!}
@if ($brand->support_email)
Questions? {!! $brand->support_email !!}
@endif
{!! $brand->company_legal_name ?: $brand->name !!}@if ($brand->company_address) · {!! $brand->company_address !!}@endif
