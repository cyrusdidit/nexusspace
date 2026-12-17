(() => {
    'use strict';

    const accountId = document.documentElement.dataset.siteThemeUser || '';
    const storageKey = accountId ? `nexusspace-site-theme-v1:user:${accountId}` : null;
    const themes = [
        { id: 'blue', name: 'Nexus blue', background: '#d7efff' },
        { id: 'pink', name: 'Rose pink', background: '#f9e3ec' },
        { id: 'lavender', name: 'Lavender', background: '#eee8f8' },
        { id: 'mint', name: 'Mint', background: '#e1f3eb' },
        { id: 'midnight', name: 'Midnight blue', background: '#101a2b' }
    ];

    function readTheme() {
        if (!storageKey) return 'blue';
        try {
            const value = localStorage.getItem(storageKey);
            return themes.some(theme => theme.id === value) ? value : 'blue';
        } catch (_) {
            return 'blue';
        }
    }

    function applyTheme(themeId, persist = false) {
        const validTheme = themes.some(theme => theme.id === themeId) ? themeId : 'blue';
        document.documentElement.dataset.siteTheme = validTheme;
        if (persist && storageKey) {
            try { localStorage.setItem(storageKey, validTheme); } catch (_) { /* Keep this tab usable when storage is disabled. */ }
        }
        document.querySelectorAll('[data-site-theme-choice]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.siteThemeChoice === validTheme));
        });
    }

    function createPicker() {
        const section = document.createElement('section');
        section.className = 'site-theme-picker';
        section.setAttribute('aria-label', 'Whole-site color theme');
        const heading = document.createElement('h3');
        heading.textContent = 'Whole-site color theme';
        const choices = document.createElement('div');
        choices.className = 'site-theme-choices';
        choices.setAttribute('role', 'group');
        choices.setAttribute('aria-label', 'Choose a whole-site color theme');

        themes.forEach(theme => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'site-theme-choice';
            button.dataset.siteThemeChoice = theme.id;
            button.setAttribute('aria-label', theme.name);
            button.setAttribute('aria-pressed', 'false');
            const swatch = document.createElement('span');
            swatch.className = 'site-theme-swatch site-theme-swatch--' + theme.id;
            swatch.setAttribute('aria-hidden', 'true');
            const label = document.createElement('span');
            label.textContent = theme.name;
            button.append(swatch, label);
            button.addEventListener('click', () => applyTheme(theme.id, true));
            choices.append(button);
        });

        section.append(heading, choices);
        return section;
    }

    function addPickers() {
        const placements = [
            ['[data-dashboard-appearance-panel] > header', 'afterend'],
            ['[data-message-customization] > header', 'afterend'],
            ['[data-profile-appearance-panel] > header', 'afterend'],
            ['[data-profile-cover-panel] > header', 'afterend'],
            ['.profile-customization-tools > .profile-customization-tabs', 'beforebegin']
        ];
        placements.forEach(([selector, position]) => {
            document.querySelectorAll(selector).forEach(anchor => {
                if (anchor.parentElement.querySelector(':scope > .site-theme-picker')) return;
                anchor.insertAdjacentElement(position, createPicker());
            });
        });
        applyTheme(readTheme());
    }

    applyTheme(readTheme());
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', addPickers, { once: true });
    } else {
        addPickers();
    }
    window.addEventListener('storage', event => {
        if (storageKey && event.key === storageKey) applyTheme(readTheme());
    });
})();
