-- Quiz library: one row per saved quiz.
-- Paste all of this into Supabase → SQL Editor → New query, and click Run. Safe to run once on a new project.
--
-- Each row belongs to the person who saved it (owner). Row Level Security means a signed-in person can
-- only ever read, change or delete their own rows, whatever the web pages do. People who aren't
-- signed in can't see anything.

create table if not exists public.quizzes (
  id          uuid primary key default gen_random_uuid(),
  owner       uuid not null default auth.uid() references auth.users (id) on delete cascade,
  title       text not null default 'Untitled quiz',
  data        jsonb not null,                       -- the same contents as a Save quiz .json file
  revision    integer not null default 1,           -- goes up by one on every change; used to spot edits from another laptop
  created_at  timestamptz not null default now(),
  updated_at  timestamptz not null default now()
);

create index if not exists quizzes_owner_updated on public.quizzes (owner, updated_at desc);

alter table public.quizzes enable row level security;

drop policy if exists "Read own quizzes"   on public.quizzes;
drop policy if exists "Add own quizzes"    on public.quizzes;
drop policy if exists "Change own quizzes" on public.quizzes;
drop policy if exists "Delete own quizzes" on public.quizzes;

create policy "Read own quizzes"   on public.quizzes for select to authenticated using (owner = (select auth.uid()));
create policy "Add own quizzes"    on public.quizzes for insert to authenticated with check (owner = (select auth.uid()));
create policy "Change own quizzes" on public.quizzes for update to authenticated using (owner = (select auth.uid())) with check (owner = (select auth.uid()));
create policy "Delete own quizzes" on public.quizzes for delete to authenticated using (owner = (select auth.uid()));

revoke all on public.quizzes from anon;
grant select, insert, update, delete on public.quizzes to authenticated;

-- On every change: stamp the time, bump the revision, and never let the owner be changed.
create or replace function public.quizzes_touch() returns trigger
language plpgsql set search_path = '' as $$
begin
  new.updated_at := now();
  new.revision   := old.revision + 1;
  new.owner      := old.owner;
  new.created_at := old.created_at;
  return new;
end $$;

drop trigger if exists quizzes_touch on public.quizzes;
create trigger quizzes_touch before update on public.quizzes
  for each row execute function public.quizzes_touch();
