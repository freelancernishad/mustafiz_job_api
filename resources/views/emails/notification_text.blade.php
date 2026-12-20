{{ $heading }}

Hello {{ $greetingName }},

@foreach($paragraphs as $p)
{{ $p }}

@endforeach
@if(!empty($details))
Details:
@foreach($details as $label => $value)
- {{ $label }}: {{ $value }}
@endforeach

@endif
@if($ctaText && $ctaUrl)
{{ $ctaText }}: {{ $ctaUrl }}

@endif
Questions? Contact info@mustafiz.org

--
Mustafiz Foundation
74-09 37th Avenue Suite 203B, Jackson Heights, NY 11372
Phone: 1-833 711 4030 | +1 (646) 586-3891
Website: https://mustafiz.org
Privacy Policy: https://mustafiz.org/privacy-policy
(c) {{ date('Y') }} Mustafiz Foundation. All rights reserved.
