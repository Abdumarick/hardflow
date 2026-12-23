<svg viewBox="0 0 20 20" aria-hidden="true" @class([
    'h-5 w-5 shrink-0',
    'text-emerald-700' => $state === 'safe',
    'text-amber-600' => $state === 'reset',
    'text-rose-700' => $state === 'protected',
])>
    <circle cx="10" cy="10" r="9" fill="currentColor" />
    @if($state === 'safe')
        <path d="m5.8 10.2 2.8 2.9 5.6-6" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
    @elseif($state === 'reset')
        <path d="M10 5.5v5" stroke="white" stroke-width="2.2" stroke-linecap="round"/>
        <circle cx="10" cy="14" r="1.2" fill="white"/>
    @else
        <path d="M7.4 9V7.4a2.6 2.6 0 0 1 5.2 0V9" fill="none" stroke="white" stroke-width="1.6"/>
        <rect x="5.8" y="8.5" width="8.4" height="6.2" rx="1.5" fill="white"/>
    @endif
</svg>
