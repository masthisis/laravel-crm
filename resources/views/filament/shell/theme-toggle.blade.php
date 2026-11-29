{{-- Round light/dark toggle (analytics ThemeToggle.jsx); drives Filament's own theme store --}}
<button
    type="button"
    x-data
    x-on:click="crmToggleTheme()"
    x-bind:title="$store.theme === 'dark' ? 'تغییر به حالت روشن' : 'تغییر به حالت تیره'"
    aria-label="تغییر پوسته"
    class="an-icon-btn {{ $class ?? '' }}"
>
    <svg x-show="$store.theme === 'dark'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
    <svg x-show="$store.theme !== 'dark'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
</button>
