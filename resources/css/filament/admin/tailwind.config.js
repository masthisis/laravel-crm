import preset from '../../../../vendor/filament/filament/tailwind.config.preset'

/** One theme for both panels (admin + agent); colour names mirror the analytics dashboard tokens. */
export default {
    presets: [preset],
    content: [
        './app/Filament/**/*.php',
        './app/Providers/Filament/**/*.php',
        './resources/views/**/*.blade.php',
        './vendor/filament/**/*.blade.php',
    ],
    theme: {
        extend: {
            colors: {
                page: 'var(--page)',
                surface: 'var(--surface)',
                'surface-raised': 'var(--surface-raised)',
                fg: 'var(--foreground)',
                secondary: 'var(--secondary)',
                muted: 'var(--muted)',
                line: 'var(--border)',
                accent: 'var(--accent)',
                'accent-soft': 'var(--accent-soft)',
                'cat-1': 'var(--cat-1)',
                'cat-2': 'var(--cat-2)',
                'cat-3': 'var(--cat-3)',
                'cat-4': 'var(--cat-4)',
                'cat-5': 'var(--cat-5)',
                'cat-6': 'var(--cat-6)',
                'cat-7': 'var(--cat-7)',
                good: 'var(--good)',
                critical: 'var(--critical)',
            },
        },
    },
}
