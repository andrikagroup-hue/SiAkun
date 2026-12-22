-- SiAkun v2 — Kontak (Customer / Supplier / Subcon)
-- Aman dijalankan ulang (idempotent). Tidak mengubah tabel lain.

create table if not exists public.siakun_contacts(
  id uuid primary key default gen_random_uuid(),
  name text not null,
  types text[] not null default '{}',          -- Customer / Supplier / Subcon (boleh lebih dari satu)
  tax_status text not null default '',          -- PKP / Non-PKP / '' (belum diketahui)
  npwp text not null default '',
  address text not null default '',
  pics jsonb not null default '[]'::jsonb,      -- [{name,title,phone,email}]
  bank_name text not null default '',
  bank_account text not null default '',
  bank_holder text not null default '',
  top text not null default '',                 -- Cash / 7 / 14 / 30 / teks lain
  notes text not null default '',
  created_by text, created_at timestamptz not null default now(),
  updated_by text, updated_at timestamptz not null default now()
);
alter table public.siakun_contacts enable row level security;
create unique index if not exists siakun_contacts_name_uq on public.siakun_contacts (lower(btrim(name)));

-- Quotation yang memakai kontak: lewat data.contact_id, atau nama customer yang sama persis
create or replace function public.siakun_contact_usage(p_id uuid, p_name text)
returns text language sql stable security definer set search_path to '' as $$
  select string_agg(distinct q.number, ', ' order by q.number)
  from public.siakun_quotations q
  where q.data->>'contact_id' = p_id::text or lower(btrim(q.customer)) = lower(btrim(p_name));
$$;

create or replace function public.siakun_contact_list(p_session_token text)
returns jsonb language plpgsql security definer set search_path to '' as $$
begin
  perform public.siakun_require_session(p_session_token,null);
  return coalesce((select jsonb_agg(to_jsonb(c) || jsonb_build_object('used_in', public.siakun_contact_usage(c.id,c.name)) order by lower(c.name))
                   from public.siakun_contacts c), '[]'::jsonb);
end;$$;

create or replace function public.siakun_contact_save(p_session_token text, p_id uuid, p_data jsonb)
returns jsonb language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; v_name text:=btrim(coalesce(p_data->>'name',''));
        v_types text[]; v_tax text:=coalesce(p_data->>'tax_status',''); v_npwp text:=btrim(coalesce(p_data->>'npwp',''));
        r public.siakun_contacts;
begin
  u:=public.siakun_require_session(p_session_token,null);
  if v_name='' then raise exception 'Nama kontak wajib diisi'; end if;
  select coalesce(array_agg(t),'{}') into v_types from jsonb_array_elements_text(coalesce(p_data->'types','[]'::jsonb)) t
    where t in ('Customer','Supplier','Subcon');
  if array_length(v_types,1) is null then raise exception 'Pilih minimal satu jenis kontak'; end if;
  if v_tax not in ('','PKP','Non-PKP','Overseas') then raise exception 'Status pajak tidak valid'; end if;
  if v_tax='PKP' and v_npwp='' then raise exception 'NPWP wajib diisi untuk PKP'; end if;
  if exists(select 1 from public.siakun_contacts where lower(btrim(name))=lower(v_name) and (p_id is null or id<>p_id)) then
    raise exception 'Kontak dengan nama "%" sudah ada', v_name; end if;
  if p_id is null then
    insert into public.siakun_contacts(name,types,tax_status,npwp,address,pics,bank_name,bank_account,bank_holder,top,notes,created_by,updated_by)
    values(v_name,v_types,v_tax,v_npwp,coalesce(p_data->>'address',''),coalesce(p_data->'pics','[]'::jsonb),
      coalesce(p_data->>'bank_name',''),coalesce(p_data->>'bank_account',''),coalesce(p_data->>'bank_holder',''),
      coalesce(p_data->>'top',''),coalesce(p_data->>'notes',''),u.username,u.username) returning * into r;
  else
    update public.siakun_contacts set name=v_name,types=v_types,tax_status=v_tax,npwp=v_npwp,address=coalesce(p_data->>'address',''),
      pics=coalesce(p_data->'pics','[]'::jsonb),bank_name=coalesce(p_data->>'bank_name',''),bank_account=coalesce(p_data->>'bank_account',''),
      bank_holder=coalesce(p_data->>'bank_holder',''),top=coalesce(p_data->>'top',''),notes=coalesce(p_data->>'notes',''),
      updated_by=u.username,updated_at=now() where id=p_id returning * into r;
    if not found then raise exception 'Kontak tidak ditemukan'; end if;
  end if;
  return to_jsonb(r) || jsonb_build_object('used_in', public.siakun_contact_usage(r.id,r.name));
end;$$;

create or replace function public.siakun_contact_delete(p_session_token text, p_id uuid)
returns boolean language plpgsql security definer set search_path to '' as $$
declare r public.siakun_contacts; used text;
begin
  perform public.siakun_require_session(p_session_token,null);
  select * into r from public.siakun_contacts where id=p_id for update;
  if not found then return false; end if;
  used:=public.siakun_contact_usage(r.id,r.name);
  if used is not null then raise exception 'Kontak ini tidak bisa dihapus karena dipakai di quotation: %', used; end if;
  delete from public.siakun_contacts where id=p_id;
  return true;
end;$$;

revoke all on function public.siakun_contact_usage(uuid,text), public.siakun_contact_list(text),
  public.siakun_contact_save(text,uuid,jsonb), public.siakun_contact_delete(text,uuid) from public;
grant execute on function public.siakun_contact_list(text), public.siakun_contact_save(text,uuid,jsonb),
  public.siakun_contact_delete(text,uuid) to anon, authenticated;
