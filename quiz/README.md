# Quiz night

Runs a pub quiz from the browser: questions, score entry, a projector leaderboard, a cartwall for sounds,
and an online **quiz library** so you can keep any number of quizzes and open them on any laptop.

Open **start.html** (or the site's address; `index.html` sends you there).

| Page | What it's for |
| --- | --- |
| `start.html` | Quiz title, teams, entry fee and prize pot, notes, the quiz library, and buttons to open everything else |
| `quiz.html` | Questions and answers, one tab per round |
| `quiz_files/scoreboard.html` | Score entry and countdown. Sends scores to the leaderboard |
| `quiz_files/leaderboard.html` | The projector display |
| `quiz_files/cartwall.html` | Sound buttons |

## How the quiz library works

- The pages always work on **the current quiz**, which is kept in the browser on this laptop. That's what
  keeps a quiz night running even if the internet drops.
- **Save to library** (on the Start page) keeps the current quiz online. From then on, changes save to it
  automatically every few seconds while you're signed in, from the Start, Quiz and Scoreboard pages.
- **Open** copies a library quiz in as the current quiz. **Save as new**, **Duplicate**, **Rename** and
  **Delete** do what they say. **New quiz** clears everything for a fresh start.
- If a quiz was changed on another laptop since you opened it here, autosave stops rather than overwrite
  those changes. The Start page tells you. Then either **Save to library**, which keeps this laptop's version,
  or **Open** it again, which gets the other version.
- Anyone can sign in with their email address and keep their own quizzes. Each person can see and change
  only their own. The database enforces this (Row Level Security), not just the web pages.
- Save quiz and Load quiz on the Quiz page still work as before, for keeping a copy as a file.

**Not in the library:** the cartwall's sound files stay in the browser on each laptop. Load them on the
laptop you'll use on the night. The leaderboard window has to run on the same laptop and browser as the scoreboard.

## One-time setup

### 1. Supabase (the library's database, free)

1. Create a free account at <https://supabase.com> and make a **New project**. Any name and region will do.
   Keep the database password somewhere safe. The pages don't need it.
2. Go to **SQL Editor → New query**, paste in everything from [`supabase/schema.sql`](supabase/schema.sql),
   and click **Run**.
3. Go to **Authentication → URL Configuration**:
   - **Site URL**: your GitHub Pages address followed by `start.html`, for example
     `https://YOUR-NAME.github.io/quiz/start.html`
   - **Redirect URLs**: add `https://YOUR-NAME.github.io/quiz/**`
     (and `http://localhost:8080/**` if you test on your own computer)
4. Go to **Project Settings → API**, or click the project's **Connect** button. Copy the **Project URL** and the
   **anon / publishable** key into [`quiz_files/config.js`](quiz_files/config.js).
   Both of these are meant to be public. **Never** put the `service_role` / secret key in there.

Sign-in emails: Supabase's built-in email service only sends a few emails an hour. That's fine for
a handful of people. If lots of people will sign up, set up your own email sender under
**Authentication → Emails → SMTP Settings**.

### 2. GitHub Pages (the website, free)

1. Create a repository on GitHub, for example `quiz`, and push this folder to it.
2. In the repository, go to **Settings → Pages**, choose **Deploy from a branch**, pick the branch, for example
   `main`, and the `/ (root)` folder, and save.
3. After a minute or so, the site is at `https://YOUR-NAME.github.io/quiz/`.

Keep the Supabase **Site URL** and **Redirect URLs** in step 1.3 matching this address.

## Testing on your own computer

The library sign-in needs the pages served over `http://localhost`, not opened as files. For example, in
PowerShell, run `powershell -ExecutionPolicy Bypass -File tools\serve.ps1` from this folder and open
<http://localhost:8080/start.html>.
