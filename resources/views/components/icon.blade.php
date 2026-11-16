@props(['name'])
@php
    $paths = [
        'home' => '<path d="M4 10.5 12 4l8 6.5"/><path d="M7 10v9h10v-9"/>',
        'search' => '<circle cx="11" cy="11" r="6"/><path d="m20 20-3.5-3.5"/>',
        'users' => '<circle cx="9" cy="8" r="2.5"/><path d="M4.5 18c.4-2.2 2-3.5 4.5-3.5s4.1 1.3 4.5 3.5"/><circle cx="16.5" cy="9" r="2"/><path d="M15 14.5c1.4.3 2.5 1.3 3 2.8"/>',
        'quote' => '<path d="M7 3.5h7l4 4V20H7z"/><path d="M14 3.5V8h4"/><path d="M10 12h5M10 16h5"/>',
        'policy' => '<path d="M12 3.5 5.5 6.2v5.4c0 3.6 2.6 6 6.5 7.4 3.9-1.4 6.5-3.8 6.5-7.4V6.2z"/>',
        'layers' => '<path d="M12 4 4 8l8 4 8-4-8-4z"/><path d="m4 12 8 4 8-4"/><path d="m4 16 8 4 8-4"/>',
        'renew' => '<path d="M20 12a8 8 0 1 1-2.3-5.7"/><path d="M20 4v5h-5"/>',
        'task' => '<path d="M8 6h11M8 12h11M8 18h11"/><path d="M4 6h.01M4 12h.01M4 18h.01"/>',
        'chat' => '<path d="M6 6.5h12v8H9l-3 2.5z"/>',
        'box' => '<path d="M4 8l8-4 8 4-8 4-8-4z"/><path d="M4 8v8l8 4 8-4V8"/>',
        'sliders' => '<path d="M4 8h16M4 16h16"/><circle cx="9" cy="8" r="2"/><circle cx="15" cy="16" r="2"/>',
        'building' => '<path d="M4 20h16M6 20V6h8v14M14 10h4v10"/><path d="M8 9h2M8 13h2"/>',
        'car' => '<path d="M4 15h16"/><path d="M6 15l1.5-4.5h9L18 15"/><path d="M5 15v3h2.2M16.8 18H19v-3"/><circle cx="7.5" cy="18" r="1.2"/><circle cx="16.5" cy="18" r="1.2"/>',
        'finance' => '<path d="M4 19V9l8-4 8 4v10"/><path d="M8 19v-6h8v6"/>',
        'file' => '<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5"/>',
        'claim' => '<path d="M12 3.5 5.5 6.2v5.4c0 3.6 2.6 6 6.5 7.4 3.9-1.4 6.5-3.8 6.5-7.4V6.2z"/><path d="M12 8.5v4"/><circle cx="12" cy="15.2" r=".7" fill="currentColor" stroke="none"/>',
        'chart' => '<path d="M4 17.5h16"/><path d="M6 14.5 10 10l3 2.5 5-6"/>',
        'spark' => '<path d="M12 3v6M12 15v6M3 12h6M15 12h6"/><circle cx="12" cy="12" r="2"/>',
        'team' => '<circle cx="8" cy="9" r="2.5"/><circle cx="16" cy="9" r="2.5"/><path d="M3.5 19c.5-2.5 2.2-4 4.5-4s4 1.5 4.5 4M12 19c.4-2 1.8-3.4 4-3.4 2.3 0 3.8 1.4 4.4 3.4"/>',
        'brand' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="3"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7 0l2-2a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-2 2a5 5 0 0 0 7 7l1-1"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 3.5v2.2M12 18.3V20.5M3.5 12h2.2M18.3 12h2.2M5.8 5.8l1.6 1.6M16.6 16.6l1.6 1.6M18.2 5.8l-1.6 1.6M7.4 16.6l-1.6 1.6"/>',
        'check' => '<path d="M5 12.5 9.2 17 19 7"/>',
    ];
@endphp
<svg {{ $attributes->merge(['viewBox' => '0 0 24 24', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.6', 'stroke-linecap' => 'round', 'stroke-linejoin' => 'round', 'aria-hidden' => 'true']) }}>{!! $paths[$name] ?? $paths['home'] !!}</svg>
