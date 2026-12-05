{{-- Every email the portal sends (Modules\Notifications\Application\EmailTemplates::mail): the branded layout. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $brand->name }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f5f7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2933;-webkit-text-size-adjust:100%">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7">
<tr><td align="center" style="padding:32px 16px">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px">
        <tr><td style="padding:0 4px 20px">
            <a href="{{ $portal }}" style="text-decoration:none;color:#111827;font-size:18px;font-weight:700">
                @if ($logo)
                    <img src="{{ $logo }}" alt="{{ $brand->name }}" height="32" style="height:32px;vertical-align:middle;border:0;margin-right:8px">
                @endif
                <span style="vertical-align:middle">{{ $brand->name }}</span>
            </a>
        </td></tr>
        <tr><td style="background:#ffffff;border-radius:12px;border-top:4px solid {{ $colour }};padding:32px;font-size:15px;line-height:1.6">
            <div class="email-body">{!! $html !!}</div>
            @if ($button)
                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:24px 0 4px"><tr><td style="border-radius:8px;background:{{ $colour }}">
                    <a href="{{ $button[1] }}" style="display:inline-block;padding:12px 22px;color:#ffffff;font-weight:600;text-decoration:none;border-radius:8px">{{ $button[0] }}</a>
                </td></tr></table>
                <p style="margin:16px 0 0;font-size:12px;color:#6b7280">If the button doesn't work, copy this link into your browser:<br><a href="{{ $button[1] }}" style="color:{{ $colour }};word-break:break-all">{{ $button[1] }}</a></p>
            @endif
        </td></tr>
        <tr><td style="padding:20px 8px;font-size:12px;line-height:1.6;color:#6b7280;text-align:center">
            <p style="margin:0 0 6px">{{ $why }}</p>
            @if ($brand->support_email)
                <p style="margin:0 0 6px">Questions? <a href="mailto:{{ $brand->support_email }}" style="color:#6b7280">{{ $brand->support_email }}</a></p>
            @endif
            <p style="margin:0 0 6px">{{ $brand->company_legal_name ?: $brand->name }}@if ($brand->company_address) · {{ $brand->company_address }}@endif</p>
            @if ($brand->website_url || $brand->status_page_url)
                <p style="margin:0 0 6px">@if ($brand->website_url)<a href="{{ $brand->website_url }}" style="color:#6b7280">Website</a>@endif @if ($brand->website_url && $brand->status_page_url) · @endif @if ($brand->status_page_url)<a href="{{ $brand->status_page_url }}" style="color:#6b7280">Service status</a>@endif</p>
            @endif
            @if ($legal !== [])
                <p style="margin:0">@foreach ($legal as [$title, $url])<a href="{{ $url }}" style="color:#6b7280">{{ $title }}</a>@unless ($loop->last) · @endunless @endforeach</p>
            @endif
        </td></tr>
    </table>
</td></tr>
</table>
<style>.email-body p{margin:0 0 14px}.email-body ul,.email-body ol{margin:0 0 14px;padding-left:22px}.email-body li p{margin:0 0 4px}.email-body a{color:{{ $colour }}}.email-body h2,.email-body h3{margin:0 0 10px;color:#111827}</style>
</body>
</html>
