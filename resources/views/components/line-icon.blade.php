@props(['name'])
<svg {{ $attributes->merge(['class' => 'line-icon', 'viewBox' => '0 0 24 24', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.7', 'aria-hidden' => 'true']) }}>
    @switch($name)
        @case('mail')
            <path d="M4 6h16v12H4z"/><path d="m4 7 8 6 8-6"/>
            @break
        @case('phone')
            <path d="M8 4h3l1.5 3.5-2 1.2a12 12 0 0 0 5 5l1.2-2L20 13v3a2 2 0 0 1-2.2 2A16 16 0 0 1 4 6.2 2 2 0 0 1 6 4h2z"/>
            @break
        @case('person')
            <circle cx="12" cy="8" r="3"/><path d="M5.5 19a6.5 6.5 0 0 1 13 0"/>
            @break
        @case('shield')
            <path d="M12 3 5 6v6c0 4.2 2.8 7.2 7 9 4.2-1.8 7-4.8 7-9V6z"/>
            @break
        @case('document')
            <path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>
            @break
        @case('check')
            <rect x="4" y="4" width="16" height="16" rx="3"/><path d="m8 12 2.5 2.5L16 9"/>
            @break
        @case('plus')
            <circle cx="12" cy="12" r="8"/><path d="M12 8v8M8 12h8"/>
            @break
        @case('chevron')
            <path d="m9 6 6 6-6 6"/>
            @break
        @case('activity')
            <path d="M4 19V5M4 19h16"/><path d="m7 14 3-4 3 3 4-6"/>
            @break
        @case('note')
            <path d="M7 3h8l4 4v14H7z"/><path d="M15 3v4h4M9 12h6M9 16h4"/>
            @break
        @case('bell')
            <path d="M6 16V10a6 6 0 1 1 12 0v6l1.5 2h-15z"/><path d="M10 19a2 2 0 0 0 4 0"/>
            @break
        @case('open')
            <path d="M8 5H5v14h14v-3"/><path d="M11 13 19 5M14 5h5v5"/>
            @break
        @case('complete')
            <circle cx="12" cy="12" r="8"/><path d="m8.5 12.2 2.3 2.3 4.7-5"/>
            @break
        @case('calendar')
            <rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16"/>
            @break
        @case('reassign')
            <circle cx="9" cy="8" r="2.5"/><circle cx="16" cy="9" r="2"/><path d="M4.5 18a4.5 4.5 0 0 1 9 0M14 18h6M18 16v4"/>
            @break
        @case('search')
            <circle cx="11" cy="11" r="6"/><path d="m16 16 3 3"/>
            @break
        @default
            <circle cx="12" cy="12" r="8"/>
    @endswitch
</svg>
