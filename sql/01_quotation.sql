-- SiAkun v2 — Quotation module
-- Aman dijalankan ulang (idempotent). Tidak mengubah/menghapus tabel lama.

create table if not exists public.siakun_quotations(
  id uuid primary key default gen_random_uuid(),
  year int not null,
  base_no int not null,
  rev int not null default 0,
  sales_code text not null,
  number text not null,
  doc_date date not null,
  customer text not null default '',
  subject text not null default '',
  status text not null default 'Draft',
  grand_total numeric not null default 0,
  data jsonb not null default '{}'::jsonb,
  created_by text, created_at timestamptz not null default now(),
  updated_by text, updated_at timestamptz not null default now(),
  unique(year, base_no, rev)
);
alter table public.siakun_quotations enable row level security;

create table if not exists public.siakun_doc_counters(
  doc_type text not null, year int not null, last_no int not null,
  primary key(doc_type, year)
);
alter table public.siakun_doc_counters enable row level security;
-- Nomor terakhir yang sudah dipakai di luar sistem (Register: Q-194 Damkar Bekasi, Nov 2026)
insert into public.siakun_doc_counters(doc_type,year,last_no) values('Q',2026,194)
  on conflict (doc_type,year) do nothing;

create or replace function public.siakun_roman(p_month int) returns text
language sql immutable set search_path to '' as $$
  select (array['I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'])[p_month];
$$;

create or replace function public.siakun_q_number(p_base int, p_rev int, p_sales text, p_date date) returns text
language sql immutable set search_path to '' as $$
  select 'Q-'||p_base||case when p_rev>0 then '/Rev.'||p_rev else '' end||'/AMS/'||upper(p_sales)||'/'
         ||public.siakun_roman(extract(month from p_date)::int)||'/'||extract(year from p_date)::int;
$$;

create or replace function public.siakun_q_list(p_session_token text)
returns setof public.siakun_quotations
language plpgsql security definer set search_path to '' as $$
begin
  perform public.siakun_require_session(p_session_token,null);
  return query select * from public.siakun_quotations order by year desc, base_no desc, rev desc;
end;$$;

create or replace function public.siakun_q_next_number(p_session_token text, p_sales text, p_date date)
returns text language plpgsql security definer set search_path to '' as $$
declare v_last int; v_max int; y int:=extract(year from p_date)::int;
begin
  perform public.siakun_require_session(p_session_token,null);
  select last_no into v_last from public.siakun_doc_counters where doc_type='Q' and year=y;
  select max(base_no) into v_max from public.siakun_quotations where year=y;
  return public.siakun_q_number(greatest(coalesce(v_last,100),coalesce(v_max,100))+1,0,coalesce(nullif(p_sales,''),'RS'),p_date);
end;$$;

-- Simpan quotation. p_id null = quotation baru (nomor otomatis). Hanya status Draft yang boleh diubah.
create or replace function public.siakun_q_save(p_session_token text, p_id uuid, p_doc jsonb)
returns public.siakun_quotations language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; r public.siakun_quotations; d date; s text; y int; n int; v_last int; v_max int;
begin
  u:=public.siakun_require_session(p_session_token,null);
  d:=coalesce(nullif(p_doc->>'date','')::date,current_date);
  s:=upper(coalesce(nullif(trim(p_doc->>'sales_code'),''),'RS'));
  if p_id is null then
    y:=extract(year from d)::int;
    insert into public.siakun_doc_counters(doc_type,year,last_no) values('Q',y,100) on conflict do nothing;
    select last_no into v_last from public.siakun_doc_counters where doc_type='Q' and year=y for update;
    select max(base_no) into v_max from public.siakun_quotations where year=y;
    n:=greatest(v_last,coalesce(v_max,100))+1;
    update public.siakun_doc_counters set last_no=n where doc_type='Q' and year=y;
    insert into public.siakun_quotations(year,base_no,rev,sales_code,number,doc_date,customer,subject,status,grand_total,data,created_by,updated_by)
    values(y,n,0,s,public.siakun_q_number(n,0,s,d),d,coalesce(p_doc->>'to',''),coalesce(p_doc->>'subject',''),'Draft',
           coalesce((p_doc->>'grand_total')::numeric,0),p_doc,u.username,u.username)
    returning * into r;
    return r;
  end if;
  select * into r from public.siakun_quotations where id=p_id for update;
  if not found then raise exception 'Quotation tidak ditemukan'; end if;
  if r.status<>'Draft' then raise exception 'Quotation % sudah %, tidak bisa diubah. Buat revisi.', r.number, r.status; end if;
  update public.siakun_quotations set
    sales_code=s, doc_date=d, number=public.siakun_q_number(r.base_no,r.rev,s,d),
    customer=coalesce(p_doc->>'to',''), subject=coalesce(p_doc->>'subject',''),
    grand_total=coalesce((p_doc->>'grand_total')::numeric,0), data=p_doc,
    updated_by=u.username, updated_at=now()
  where id=p_id returning * into r;
  return r;
end;$$;

-- Ubah status: Terkirim, Diterima, Ditolak, Batal (Draft hanya dari Terkirim oleh Admin)
create or replace function public.siakun_q_set_status(p_session_token text, p_id uuid, p_status text)
returns public.siakun_quotations language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; r public.siakun_quotations;
begin
  u:=public.siakun_require_session(p_session_token,null);
  if p_status not in ('Draft','Terkirim','Diterima','Ditolak','Batal') then raise exception 'Status tidak valid'; end if;
  select * into r from public.siakun_quotations where id=p_id for update;
  if not found then raise exception 'Quotation tidak ditemukan'; end if;
  if r.status='Direvisi' then raise exception 'Quotation ini sudah digantikan revisi berikutnya'; end if;
  if p_status='Draft' and u.role not in ('Admin','Director') then raise exception 'Hanya Admin yang bisa membuka kembali ke Draft'; end if;
  update public.siakun_quotations set status=p_status, updated_by=u.username, updated_at=now() where id=p_id returning * into r;
  return r;
end;$$;

-- Buat revisi: salin quotation, rev+1, versi lama jadi 'Direvisi' (tetap disimpan = jejak rekam)
create or replace function public.siakun_q_revise(p_session_token text, p_id uuid)
returns public.siakun_quotations language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; o public.siakun_quotations; r public.siakun_quotations; nr int; d date:=current_date;
begin
  u:=public.siakun_require_session(p_session_token,null);
  select * into o from public.siakun_quotations where id=p_id for update;
  if not found then raise exception 'Quotation tidak ditemukan'; end if;
  if o.status='Draft' then raise exception 'Masih Draft — langsung edit saja, tidak perlu revisi'; end if;
  select max(rev)+1 into nr from public.siakun_quotations where year=o.year and base_no=o.base_no;
  insert into public.siakun_quotations(year,base_no,rev,sales_code,number,doc_date,customer,subject,status,grand_total,data,created_by,updated_by)
  values(o.year,o.base_no,nr,o.sales_code,public.siakun_q_number(o.base_no,nr,o.sales_code,d),d,o.customer,o.subject,'Draft',o.grand_total,
         jsonb_set(o.data,'{date}',to_jsonb(d::text)),u.username,u.username)
  returning * into r;
  update public.siakun_quotations set status='Direvisi', updated_by=u.username, updated_at=now() where id=o.id;
  return r;
end;$$;

-- Hapus: hanya Draft
create or replace function public.siakun_q_delete(p_session_token text, p_id uuid)
returns boolean language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; r public.siakun_quotations; prev uuid;
begin
  u:=public.siakun_require_session(p_session_token,null);
  select * into r from public.siakun_quotations where id=p_id for update;
  if not found then return false; end if;
  if r.status<>'Draft' then raise exception 'Hanya Draft yang boleh dihapus'; end if;
  delete from public.siakun_quotations where id=p_id;
  if r.rev>0 then -- kembalikan versi sebelumnya dari 'Direvisi'
    update public.siakun_quotations set status='Terkirim' where year=r.year and base_no=r.base_no and rev=r.rev-1 and status='Direvisi';
  else -- nomor terakhir dikembalikan supaya tidak bolong
    update public.siakun_doc_counters set last_no=r.base_no-1 where doc_type='Q' and year=r.year and last_no=r.base_no;
  end if;
  return true;
end;$$;

-- Import data lama apa adanya (nomor asli dipertahankan). Khusus Admin.
create or replace function public.siakun_q_import(p_session_token text, p_rows jsonb)
returns int language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; x jsonb; c int:=0;
begin
  u:=public.siakun_require_session(p_session_token,array['Admin']);
  for x in select * from jsonb_array_elements(p_rows) loop
    insert into public.siakun_quotations(year,base_no,rev,sales_code,number,doc_date,customer,subject,status,grand_total,data,created_by,updated_by)
    values((x->>'year')::int,(x->>'base_no')::int,(x->>'rev')::int,x->>'sales_code',x->>'number',(x->>'date')::date,
           coalesce(x->>'to',''),coalesce(x->>'subject',''),coalesce(x->>'status','Terkirim'),coalesce((x->>'grand_total')::numeric,0),
           x->'data',u.username,u.username)
    on conflict (year,base_no,rev) do nothing;
    if found then c:=c+1; end if;
  end loop;
  return c;
end;$$;

revoke all on function public.siakun_q_list(text), public.siakun_q_next_number(text,text,date), public.siakun_q_save(text,uuid,jsonb),
  public.siakun_q_set_status(text,uuid,text), public.siakun_q_revise(text,uuid), public.siakun_q_delete(text,uuid),
  public.siakun_q_import(text,jsonb) from public;
grant execute on function public.siakun_q_list(text), public.siakun_q_next_number(text,text,date), public.siakun_q_save(text,uuid,jsonb),
  public.siakun_q_set_status(text,uuid,text), public.siakun_q_revise(text,uuid), public.siakun_q_delete(text,uuid),
  public.siakun_q_import(text,jsonb) to anon, authenticated;
