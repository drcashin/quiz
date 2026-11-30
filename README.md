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
- **Save to library** (in the **Quiz library** pop-up on the Start page) keeps the current quiz online. From then on, changes save to it
  automatically every few seconds while you're signed in, from the Start, Quiz and Scoreboard pages.
- **Open** copies a library quiz in as the current quiz. **Save as new**, **Duplicate**, **Rename** and
  **Delete** do what they say. **New quiz** clears everything for a fresh start.
- If a quiz was changed on another laptop since you opened it here, autosave stops rather than overwrite
  those changes. The Start page tells you. Then either **Save to library**, which keeps this laptop's version,
  or **Open** it again, which gets the other version.
- Each person has their own account: an **email address and password**. Make one with **Create account** in the
  library pop-up (the **Quiz library** button on the Start page). Sign in on any laptop to see all your quizzes.
  Each person can see and change only their own. The database enforces this (Row Level Security), not just the web pages.
- When you sign in, or come back to the Start page, the quiz open on this laptop is swapped for its latest version if
  it was saved from another laptop since, as long as nothing was changed here in the meantime.
- **Forgot password?** emails a link to choose a new one. **Change password** is in the library pop-up once signed in.
- **Save to file** and **Load from file**, at the bottom of the Quiz library pop-up, keep a copy of a quiz as a .json file or bring one in.

**The cartwall goes with the quiz.** Each quiz keeps its own carts (which sound is on which cart, names,
colours, modes, gains and pages) in the library and in quiz files. The sound files themselves never go
online: choose your **sounds folder** (for example on OneDrive) with the button at the top of the cartwall, once
per laptop. Carts loaded from that folder remember where their file is inside it, and load it by themselves on
any laptop that has the same folder, and whenever you open a quiz that uses it. Files from elsewhere only play
on the laptop they were loaded on. The browser asks to read the folder again after it restarts (one click on
the cartwall), unless you choose **Allow on every visit**. Needs Edge or Chrome.
The leaderboard window has to run on the same laptop and browser as the scoreboard.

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

Accounts:
- Sign-in uses email and password (Supabase's Email provider, on by default under **Authentication → Sign In / Providers**).
- **Confirm email** (same place) is on by default: a new account gets an email to click before it can sign in. Turn it off
  if you'd rather new accounts work straight away.
- To make accounts yourself instead of letting anyone sign up, turn off **Allow new users to sign up** and add people under
  **Authentication → Users → Add user** with an email address and password.
- Supabase's built-in email service only sends a few emails an hour (confirmations and password resets). That's fine for
  a handful of people. For more, set up your own email sender under **Authentication → Emails → SMTP Settings**.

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

## WordPress version

The same pages also run on a WordPress site as a plugin (`wordpress/dk-quiz`): quizzes and their rounds are kept
on the site (Quizzes and Rounds in the admin screens), and everyone signs in with their WordPress account.

- Build the plugin zip with `powershell -ExecutionPolicy Bypass -File tools\build-wp-plugin.ps1`. It copies the
  current pages into the plugin, swaps in the WordPress versions of `library.js` and `config.js`
  (`wordpress/dk-quiz/app-overrides`), and writes `dist\dk-quiz.zip`.
- Upload it in WordPress under **Plugins → Add New → Upload Plugin** (choose *Replace current with uploaded* when
  updating), and activate it. The quiz app is then at `/quiz/`.
- Add people under **Users → Add New** with the **Quizmaster** role: they see and change only their own quizzes.
- Rebuild and upload the zip after changing any page, so the site gets the new version.

