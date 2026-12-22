@php
    $user = filament()->auth()->user();
    $name = $user ? filament()->getUserName($user) : '';
    $avatar = $user ? filament()->getUserAvatarUrl($user) : null;
    $hour = now()->hour;
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
@endphp

<x-filament-widgets::widget>
    <div class="vx-acct">
        <span class="vx-acct-orb vx-acct-orb-1"></span>
        <span class="vx-acct-orb vx-acct-orb-2"></span>

        <div class="vx-acct-left">
            <div class="vx-acct-avatar">
                @if ($avatar)
                    <img src="{{ $avatar }}" alt="{{ $name }}">
                @else
                    <span>{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</span>
                @endif
                <i class="vx-acct-online"></i>
            </div>

            <div>
                <p class="vx-acct-greet">{{ $greeting }} 👋</p>
                <h2 class="vx-acct-name">{{ $name }}</h2>
            </div>
        </div>

        <div class="vx-acct-actions">
            @if (filament()->hasProfile())
                <a href="{{ filament()->getProfileUrl() }}" class="vx-acct-btn vx-acct-btn-ghost">
                    <x-filament::icon icon="heroicon-m-user-circle" class="vx-acct-ico" />
                    Profile
                </a>
            @endif

            <form action="{{ filament()->getLogoutUrl() }}" method="post">
                @csrf
                <button type="submit" class="vx-acct-btn vx-acct-btn-solid">
                    <x-filament::icon icon="heroicon-m-arrow-right-start-on-rectangle" class="vx-acct-ico" />
                    Sign out
                </button>
            </form>
        </div>
    </div>

    <style>
        .vx-acct {
            --acct-blue: #3b82f6;
            position: relative; overflow: hidden;
            display: flex; flex-wrap: wrap; gap: 1rem;
            align-items: center; justify-content: space-between;
            padding: 1.4rem 1.75rem; border-radius: 1.25rem; color: #fff;
            background-color: #1e3a8a;
            background: linear-gradient(120deg, #1e3a8a 0%, #1d4ed8 100%);
            border: 1px solid rgb(255 255 255 / .12);
            box-shadow: 0 1px 2px rgb(0 0 0 / .06);
        }
        .vx-acct-orb { position: absolute; border-radius: 999px; pointer-events: none; background: #fff; }
        .vx-acct-orb-1 { width: 13rem; height: 13rem; right: -3rem; top: -6rem; opacity: .06; }
        .vx-acct-orb-2 { width: 8rem; height: 8rem; left: 38%; bottom: -5rem; opacity: .04; }

        .vx-acct-left { position: relative; z-index: 1; display: flex; align-items: center; gap: 1rem; }
        .vx-acct-avatar {
            position: relative; width: 3.5rem; height: 3.5rem; border-radius: 999px;
            display: grid; place-items: center; font-size: 1.4rem; font-weight: 700;
            background: rgb(255 255 255 / .14); border: 2px solid rgb(255 255 255 / .4);
            backdrop-filter: blur(6px);
        }
        .vx-acct-avatar img { width: 100%; height: 100%; border-radius: 999px; object-fit: cover; }
        .vx-acct-online {
            position: absolute; right: 0; bottom: 0; width: .85rem; height: .85rem; border-radius: 999px;
            background: #5f9a86; border: 2px solid #1e3a8a;
        }
        .vx-acct-greet { font-size: .8rem; font-weight: 500; opacity: .8; }
        .vx-acct-name { font-size: 1.5rem; font-weight: 700; letter-spacing: -.02em; line-height: 1.2; }

        .vx-acct-actions { position: relative; z-index: 1; display: flex; gap: .6rem; }
        .vx-acct-btn {
            display: inline-flex; align-items: center; gap: .45rem;
            padding: .55rem 1rem; border-radius: .75rem; font-size: .85rem; font-weight: 600;
            cursor: pointer; transition: transform .15s ease, background .15s ease, color .15s ease, border-color .15s ease;
        }
        .vx-acct-btn:hover { transform: translateY(-2px); }
        .vx-acct-ico { width: 1.15rem; height: 1.15rem; }
        .vx-acct-btn-ghost { background: rgb(255 255 255 / .1); border: 1px solid rgb(255 255 255 / .25); color: #fff; backdrop-filter: blur(8px); }
        .vx-acct-btn-ghost:hover { background: rgb(255 255 255 / .18); }
        .vx-acct-btn-solid { background: #fff; color: #1e40af; border: 1px solid #fff; }
        .vx-acct-btn-solid:hover { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

        /* Dark mode: flat translucent panel instead of a filled banner */
        .dark .vx-acct {
            background: rgb(255 255 255 / .03);
            border-color: rgb(255 255 255 / .08);
            box-shadow: none;
        }
        .dark .vx-acct-orb { background: var(--acct-blue); }
        .dark .vx-acct-orb-1 { opacity: .08; }
        .dark .vx-acct-orb-2 { opacity: .05; }
        .dark .vx-acct-avatar { background: rgb(59 130 246 / .15); border-color: rgb(59 130 246 / .45); }
        .dark .vx-acct-online { border-color: #111827; }
        .dark .vx-acct-greet { color: rgb(156 163 175); opacity: 1; }
        .dark .vx-acct-name { color: rgb(243 244 246); }
        .dark .vx-acct-btn-ghost { background: rgb(255 255 255 / .05); border-color: rgb(255 255 255 / .12); color: rgb(229 231 235); }
        .dark .vx-acct-btn-ghost:hover { background: rgb(255 255 255 / .1); }
        .dark .vx-acct-btn-solid { background: var(--acct-blue); border-color: var(--acct-blue); color: #fff; }
        .dark .vx-acct-btn-solid:hover { background: rgb(220 38 38 / .15); border-color: rgb(220 38 38 / .4); color: #fca5a5; }

        @media (max-width: 640px) {
            .vx-acct { padding: 1.1rem; }
            .vx-acct-name { font-size: 1.2rem; }
        }
        @media (prefers-reduced-motion: reduce) { .vx-acct-btn { transition: none; } .vx-acct-btn:hover { transform: none; } }
    </style>
</x-filament-widgets::widget>
