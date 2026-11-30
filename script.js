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
