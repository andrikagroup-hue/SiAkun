-- Pengaturan perusahaan (cap digital, dll.)
create table if not exists public.siakun_settings(
  key text primary key, value text, updated_by text, updated_at timestamptz not null default now()
);
alter table public.siakun_settings enable row level security;

create or replace function public.siakun_setting_get(p_session_token text, p_key text)
returns text language plpgsql security definer set search_path to '' as $$
begin
  perform public.siakun_require_session(p_session_token,null);
  return (select value from public.siakun_settings where key=p_key);
end;$$;

-- Hanya Admin/Director yang boleh mengganti cap perusahaan
create or replace function public.siakun_setting_set(p_session_token text, p_key text, p_value text)
returns boolean language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users;
begin
  u:=public.siakun_require_session(p_session_token,array['Admin','Director']);
  if p_key not in ('company_stamp') then raise exception 'Pengaturan tidak dikenal'; end if;
  if p_value is not null and length(p_value)>800000 then raise exception 'Gambar terlalu besar'; end if;
  insert into public.siakun_settings(key,value,updated_by) values(p_key,nullif(p_value,''),u.username)
  on conflict(key) do update set value=nullif(excluded.value,''), updated_by=u.username, updated_at=now();
  return true;
end;$$;

revoke all on function public.siakun_setting_get(text,text), public.siakun_setting_set(text,text,text) from public;
grant execute on function public.siakun_setting_get(text,text), public.siakun_setting_set(text,text,text) to anon, authenticated;
