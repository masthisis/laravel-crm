{{-- Brand block (analytics Sidebar.jsx): gradient tile, product name, panel name --}}
<div class="an-brand">
    <span class="an-brand-tile">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 6-6"/></svg>
    </span>
    <span>
        <span class="an-brand-title block">{{ config('app.name') }}</span>
        <span class="an-brand-sub block">{{ filament()->getId() === 'agent' ? 'پنل کارشناس' : 'پنل مدیریت' }}</span>
    </span>
</div>
