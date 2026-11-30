const themeButton = document.getElementById('themeBtn');
const savedTheme = document.cookie.split(';').map(cookie => cookie.trim());

function applyTheme(dark) {
    document.body.classList.toggle('dark-theme', dark);
    themeButton.textContent = dark ? 'Switch to light mode' : 'Switch to dark mode';
}

applyTheme(savedTheme.includes('savedTheme=dark'));

themeButton.addEventListener('click', function () {
    const dark = !document.body.classList.contains('dark-theme');
    applyTheme(dark);

    const theme = dark ? 'dark' : 'light';
    const secure = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `savedTheme=${theme}; Max-Age=2592000; Path=/; SameSite=Lax${secure}`;
});

const copyButton = document.getElementById('copyLink');

if (copyButton) {
    const shareInput = document.getElementById('shareUrl');
    const copyStatus = document.getElementById('copyStatus');
    let resetCopyLabel;

    copyButton.addEventListener('click', async function () {
        clearTimeout(resetCopyLabel);
        copyButton.textContent = 'Copy Link';
        copyStatus.textContent = '';

        if (navigator.clipboard && navigator.clipboard.writeText) {
            try {
                await navigator.clipboard.writeText(shareInput.value);
                copyButton.textContent = 'Copied!';
                copyStatus.textContent = 'Share link copied.';
                resetCopyLabel = setTimeout(function () {
                    copyButton.textContent = 'Copy Link';
                }, 2000);
                return;
            } catch {
                // Clipboard permission may be denied.
            }
        }

        shareInput.focus();
        shareInput.select();
        copyStatus.textContent = 'Press Ctrl+C or Command+C to copy the selected link.';
    });
}
