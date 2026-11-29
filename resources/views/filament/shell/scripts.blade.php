<script>
    // Theme tokens for scriptable Chart.js options (App\Filament\Concerns\AnalyticsChart).
    window.crmCss = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim()

    // Flip light/dark through Filament's own event so its store, charts and localStorage stay in sync.
    window.crmToggleTheme = () => {
        const next = window.Alpine.store('theme') === 'dark' ? 'light' : 'dark'
        document.documentElement.classList.toggle('dark', next === 'dark')
        window.dispatchEvent(new CustomEvent('theme-changed', { detail: next }))
    }
</script>
