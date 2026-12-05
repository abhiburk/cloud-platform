{!! $text !!}
@if ($button)

{!! $button[0] !!}: {!! $button[1] !!}
@endif

--
{!! $why !!}
@if ($brand->support_email)
Questions? {!! $brand->support_email !!}
@endif
Service status: {!! $brand->status_page_url ?: $portal.'/status' !!}
{!! $brand->company_legal_name ?: $brand->name !!}@if ($brand->company_address) · {!! $brand->company_address !!}@endif
