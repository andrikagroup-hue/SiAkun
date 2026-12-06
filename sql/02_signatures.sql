-- SiAkun v2 — daftar penanda tangan (kode sales) + TTD digital
create table if not exists public.siakun_signers(
  code text primary key,
  name text not null default '',
  title text not null default '',
  phone text not null default '',
  signature text,            -- gambar TTD (data URL PNG)
  updated_by text, updated_at timestamptz not null default now()
);
alter table public.siakun_signers enable row level security;

insert into public.siakun_signers(code,name,title,phone) values
 ('RS','Siti Sa''diah Azzahra (Ratu)','Business Development','0812 999 97697'),
 ('FH','Faldi Haris','B2B Marketing','0812 999 97697'),
 ('JD','Juan Daniel','Exclusive Marketing','')
on conflict (code) do nothing;

create or replace function public.siakun_signer_list(p_session_token text)
returns setof public.siakun_signers language plpgsql security definer set search_path to '' as $$
begin
  perform public.siakun_require_session(p_session_token,null);
  return query select * from public.siakun_signers order by code;
end;$$;

-- Simpan/ubah penanda tangan. p_signature: null = TTD tidak diubah, '' = TTD dihapus
create or replace function public.siakun_signer_save(p_session_token text, p_code text, p_name text, p_title text, p_phone text, p_signature text default null)
returns public.siakun_signers language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; r public.siakun_signers; c text:=upper(trim(p_code));
begin
  u:=public.siakun_require_session(p_session_token,null);
  if c='' or c !~ '^[A-Z]{1,5}$' then raise exception 'Kode sales harus huruf saja (1-5 huruf), mis. RS, FH, AA'; end if;
  if p_signature is not null and length(p_signature)>600000 then raise exception 'Gambar TTD terlalu besar'; end if;
  insert into public.siakun_signers(code,name,title,phone,signature,updated_by)
  values(c,coalesce(p_name,''),coalesce(p_title,''),coalesce(p_phone,''),nullif(p_signature,''),u.username)
  on conflict (code) do update set name=excluded.name, title=excluded.title, phone=excluded.phone,
    signature=case when p_signature is null then public.siakun_signers.signature else nullif(p_signature,'') end,
    updated_by=u.username, updated_at=now()
  returning * into r;
  return r;
end;$$;

revoke all on function public.siakun_signer_list(text), public.siakun_signer_save(text,text,text,text,text,text) from public;
grant execute on function public.siakun_signer_list(text), public.siakun_signer_save(text,text,text,text,text,text) to anon, authenticated;
