document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-history-back]').forEach((backLink) => {
        backLink.addEventListener('click', (event) => {
            if (window.history.length > 1) {
                event.preventDefault();
                window.history.back();
            }
        });
    });
});
