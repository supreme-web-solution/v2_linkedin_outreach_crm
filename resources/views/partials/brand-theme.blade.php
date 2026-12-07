{{-- A white-label colour replaces the primary tokens and the blue scale, so every blue accent follows it. --}}
@if (($brand ?? null) && preg_match('/^#[0-9a-f]{6}$/', (string) $brand->primary_color))
    @php
        $mixes = [50 => ['white', 7], 100 => ['white', 14], 200 => ['white', 28], 300 => ['white', 48], 400 => ['white', 74], 500 => ['white', 90], 600 => [null, 100], 700 => ['black', 85], 800 => ['black', 72], 900 => ['black', 60], 950 => ['black', 42]];
    @endphp
    <style id="brand-theme">
        :root:root {
            --brand: {{ $brand->primary_color }};
            @foreach (['blue', 'indigo', 'sky'] as $scale)
                @foreach ($mixes as $step => [$with, $share])
                    --color-{{ $scale }}-{{ $step }}: {!! $with ? "color-mix(in oklab, var(--brand) {$share}%, {$with})" : 'var(--brand)' !!};
                @endforeach
            @endforeach
            --primary: var(--brand);
            --primary-foreground: #fff;
            --ring: var(--brand);
            --accent: color-mix(in oklab, var(--brand) 12%, white);
            --accent-foreground: color-mix(in oklab, var(--brand) 85%, black);
            --sidebar-primary: var(--brand);
            --sidebar-primary-foreground: #fff;
            --sidebar-accent: var(--accent);
            --sidebar-accent-foreground: var(--accent-foreground);
            --sidebar-ring: var(--brand);
        }

        :root:root.dark {
            --primary: color-mix(in oklab, var(--brand) 80%, white);
            --ring: var(--primary);
            --accent: color-mix(in oklab, var(--brand) 24%, #111);
            --accent-foreground: color-mix(in oklab, var(--brand) 50%, white);
            --sidebar-primary: var(--primary);
            --sidebar-accent: var(--accent);
            --sidebar-accent-foreground: var(--accent-foreground);
            --sidebar-ring: var(--primary);
        }
    </style>
@endif
