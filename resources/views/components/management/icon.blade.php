@props(['name' => 'dashboard'])

<svg {{ $attributes->merge(['class' => 'management-icon']) }}
     xmlns="http://www.w3.org/2000/svg"
     width="24"
     height="24"
     viewBox="0 0 24 24"
     fill="none"
     stroke="currentColor"
     stroke-width="1.7"
     stroke-linecap="round"
     stroke-linejoin="round"
     aria-hidden="true">

    @switch($name)

        @case('dashboard')
            <rect x="3" y="3" width="7" height="7" rx="1"/>
            <rect x="14" y="3" width="7" height="7" rx="1"/>
            <rect x="3" y="14" width="7" height="7" rx="1"/>
            <rect x="14" y="14" width="7" height="7" rx="1"/>
            @break

        @case('users')
        @case('coach')
            <circle cx="9" cy="8" r="3"/>
            <path d="M3 20v-2a6 6 0 0 1 12 0v2"/>
            <path d="M16 5a3 3 0 0 1 0 6"/>
            <path d="M17 14a5 5 0 0 1 4 5"/>
            @break

        @case('attendance')
            <rect x="3" y="5" width="18" height="16" rx="2"/>
            <path d="M16 3v4M8 3v4M3 10h18"/>
            <path d="m8 15 3 3 5-5"/>
            @break

        @case('clipboard')
            <rect x="5" y="4" width="14" height="17" rx="2"/>
            <rect x="9" y="2" width="6" height="4" rx="1"/>
            <path d="M9 11h6M9 15h6"/>
            @break

        @case('card')
            <rect x="3" y="5" width="18" height="14" rx="2"/>
            <path d="M3 10h18M7 15h4"/>
            @break

        @case('wallet')
            <rect x="3" y="5" width="18" height="15" rx="2"/>
            <path d="M3 8h18"/>
            <path d="M16 12h5v5h-5a2.5 2.5 0 0 1 0-5Z"/>
            @break

        @case('award')
            <circle cx="12" cy="8" r="5"/>
            <path d="m8 12-2 9 6-3 6 3-2-9"/>
            @break

        @case('trophy')
            <path d="M8 3h8v6a4 4 0 0 1-8 0V3Z"/>
            <path d="M8 5H4v2a4 4 0 0 0 4 4"/>
            <path d="M16 5h4v2a4 4 0 0 1-4 4"/>
            <path d="M12 13v5M8 21h8M9 18h6"/>
            @break

        @case('store')
            <path d="M4 9h16l-1 12H5L4 9Z"/>
            <path d="M9 10V6a3 3 0 0 1 6 0v4"/>
            @break

        @case('bell')
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>
            @break

        @case('shield')
            <path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Z"/>
            <path d="m9 12 2 2 4-4"/>
            @break

        @case('globe')
            <circle cx="12" cy="12" r="9"/>
            <ellipse cx="12" cy="12" rx="4" ry="9"/>
            <path d="M3 12h18"/>
            @break

        @case('settings')
            <circle cx="12" cy="12" r="4"/>
            <path d="M12 2v4M12 18v4M2 12h4M18 12h4"/>
            <path d="m5 5 3 3m8 8 3 3M19 5l-3 3M8 16l-3 3"/>
            @break

        @case('menu')
            <path d="M4 6h16M4 12h16M4 18h16"/>
            @break

        @case('logout')
            <path d="M10 3H5v18h5"/>
            <path d="M9 12h12m-5-5 5 5-5 5"/>
            @break

        @case('sun')
            <circle cx="12" cy="12" r="4"/>
            <path d="M12 2v2M12 20v2M2 12h2M20 12h2"/>
            <path d="m5 5 2 2m10 10 2 2M19 5l-2 2M7 17l-2 2"/>
            @break

        @case('moon')
            <path d="M20 15A9 9 0 0 1 9 4a9 9 0 1 0 11 11Z"/>
            @break

        @case('plus')
            <path d="M12 5v14M5 12h14"/>
            @break

        @case('arrow-right')
            <path d="M4 12h16m-6-6 6 6-6 6"/>
            @break

        @default
            <circle cx="12" cy="12" r="8"/>

    @endswitch

</svg>
