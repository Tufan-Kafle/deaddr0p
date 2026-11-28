document.addEventListener("DOMContentLoaded", function() {


    // 1. HARD-CODED SAMPLE DROPS ARRAY (Lines 6 - 29)
    // (Will be replaced by PHP/MySQL SELECT query in next 8 weeks)
    const sampleDrops = [
        {
            id: 1,
            token: "dd_9f8a7b2c",
            title: "Production DB Credentials",
            rule: "Burn After Reading (1 View)",
            attachment: "db_config.txt",
            preview: "MYSQL_ROOT_PASS=isu_cs3311_secure_99..."
        },
        {
            id: 2,
            token: "dd_4c1e8d3a",
            title: "SSH Private Key Backup",
            rule: "Expire in 10 Minutes",
            attachment: "id_rsa.pub",
            preview: "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI..."
        },
        {
            id: 3,
            token: "dd_7b2d9e1f",
            title: "Team API Token (Adzuna)",
            rule: "Expire in 1 Hour",
            attachment: "None",
            preview: "APP_ID=9481023 // API_KEY=7f8e9a0b1c..."
        }
    ];

    const dropsGrid = document.getElementById("dropsGrid");

    // Function to render the cards into the dashboard grid
    function renderDrops() {
        dropsGrid.innerHTML = "";
        for (let i = 0; i < sampleDrops.length; i++) {
            const drop = sampleDrops[i];
            const card = document.createElement("article");
            card.className = "project-card";
            card.innerHTML = `
                <div class="card-tag">${drop.rule}</div>
                <h3>${drop.title}</h3>
                <p class="tech-stack">Token: ${drop.token} | File: ${drop.attachment}</p>
                <p class="desc">${drop.preview}</p>
                <button class="btn" onclick="burnDrop(${drop.id})">View / Burn Drop</button>
            `;
            dropsGrid.appendChild(card);
        }
    }

    // Expose burn function so clicking the button removes the card
    window.burnDrop = function(id) {
        for (let i = 0; i < sampleDrops.length; i++) {
            if (sampleDrops[i].id === id) {
                alert("Opening & burning note: " + sampleDrops[i].title + "\n(In PHP backend, this triggers DELETE FROM notes WHERE id = ?)");
                sampleDrops.splice(i, 1);
                break;
            }
        }
        renderDrops();
    };

    renderDrops();


    // 2. ADD NEW DROP TO HARD-CODED ARRAY (Frontend Prototype)

    const createBtn = document.getElementById("createBtn");
    const dropTitle = document.getElementById("dropTitle");
    const inputText = document.getElementById("inputText");
    const expireRule = document.getElementById("expireRule");
    const fileAttach = document.getElementById("fileAttach");
    const statusMsg = document.getElementById("statusMsg");

    createBtn.addEventListener("click", function() {
        if (dropTitle.value.trim() === "" || inputText.value.trim() === "") {
            statusMsg.innerText = "Error: Please enter both a title and note content.";
            return;
        }

        // Check file attachment name if uploaded
        // Note: In a real application, file handling would be done on the server side.
        let fileName = "None";
        if (fileAttach.files.length > 0) {
            fileName = fileAttach.files[0].name;
        }
        // Generate a random token for the new drop
        const randomToken = "dd_" + Math.random().toString(16).substring(2, 10);

        sampleDrops.unshift({
            id: Date.now(),
            token: randomToken,
            title: dropTitle.value,
            rule: expireRule.value,
            attachment: fileName,
            preview: inputText.value.substring(0, 45) + "..."
        });

        renderDrops();
        statusMsg.innerText = "Generated share link: http://localhost/deaddrop/view.php?token=" + randomToken;
        dropTitle.value = "";
        inputText.value = "";
        document.getElementById("charCount").innerText = "0";
        document.getElementById("wordCount").innerText = "0";
    });

    
    // 3. CHARACTER & WORD COUNTER (From Class Input Demo)

    const charCount = document.getElementById("charCount");
    const wordCount = document.getElementById("wordCount");

    inputText.addEventListener("input", function() {
        const text = inputText.value;
        charCount.innerText = text.length;

        const words = text.trim() === "" ? [] : text.trim().split(/\s+/);
        wordCount.innerText = words.length;
    });


    // 4. EXPIRATION COUNTDOWN TIMER (From timer.html Demo)
    const targetTime = new Date().getTime() + (10 * 60 * 1000); // 10 mins from page load

    setInterval(() => {
        const now = new Date().getTime();
        const diff = targetTime - now;

        const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
        const seconds = Math.floor((diff % (1000 * 60)) / 1000);

        document.getElementById("counter").innerText = minutes + "m " + seconds + "s";
    }, 1000);

    // =========================================================
    // 5. COOKIE THEME SWITCHER (Reused from Homework 03)
    // =========================================================
    const themes = ["dark", "light"];
    const themeBtn = document.getElementById("themeBtn");
    const body = document.body;

    function setCookie(name, value, days) {
        let d = new Date();
        d.setTime(d.getTime() + (days * 24 * 60 * 60 * 1000));
        const expires = "expires=" + d.toUTCString();
        document.cookie = `${name}=${value}; ${expires}; path=/`;
    }

    function getCookie(name) {
        const cookies = document.cookie.split("; ");
        for (const c of cookies) {
            let [key, val] = c.split("=");
            if (key === name) {
                return val;
            }
        }
        return null;
    }

    function setTheme(themeName) {
        body.className = themeName;
        setCookie("savedTheme", themeName, 30);

        const currentIndex = themes.indexOf(themeName);
        const nextIndex = (currentIndex + 1) % themes.length;
        const nextTheme = themes[nextIndex];
        const formattedNext = nextTheme.charAt(0).toUpperCase() + nextTheme.slice(1);
        themeBtn.textContent = "Switch to " + formattedNext + " Theme";
    }

    let currentTheme = getCookie("savedTheme");
    if (!currentTheme || !themes.includes(currentTheme)) {
        currentTheme = "dark";
    }
    setTheme(currentTheme);

    themeBtn.addEventListener("click", function() {
        const saved = getCookie("savedTheme") || "dark";
        const currentIndex = themes.indexOf(saved);
        const nextIndex = (currentIndex + 1) % themes.length;
        setTheme(themes[nextIndex]);
    })

    // 6. SIGN-UP PASSWORD MATCH CHECK
    const regBtn = document.getElementById("regBtn");
    regBtn.addEventListener("click", function() {
        const pass = document.getElementById("regPass").value;
        const confirm = document.getElementById("regConfirm").value;
        const authMsg = document.getElementById("authMsg");

        if (pass === "" || pass !== confirm) {
            authMsg.innerText = "Error: Passwords do not match!";
        } else {
            authMsg.innerText = "Passwords match! Ready for PHP password_hash() on backend.";
        }
    });
});