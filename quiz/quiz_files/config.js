/* Settings for the online quiz library (Supabase).
   Fill in the two values from Supabase → Project Settings → API (or the project's Connect button):
     supabaseUrl      the Project URL, like https://abcdefghijkl.supabase.co
     supabaseAnonKey  the "anon" / "publishable" public key
   Both are meant to be public: they're safe to put on GitHub. What protects each person's quizzes is the
   Row Level Security set up by supabase/schema.sql. Never put the "service_role" / secret key here.
   Leave them blank and everything still works, just without the library. */
window.QUIZ_CONFIG = {
  supabaseUrl: 'tmbydmsqjkbllxjlztjs.supabase.co',
  supabaseAnonKey: 'sb_publishable_wJtXnkxCmmo02cLsWNPvYw_RgOjF3IW'
};
