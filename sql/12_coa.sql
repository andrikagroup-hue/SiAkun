-- SiAkun v2 — Chart of Accounts (CoA) baru, kode X-XXXXX (SAK EP)
-- Aman dijalankan ulang. Tidak menyentuh tabel lain / CoA lama.

create table if not exists public.siakun_accounts(
  code text primary key check (code ~ '^[1-9]-[0-9]{5}$'),
  name text not null,
  class smallint not null check (class between 1 and 9),
  kind text not null default 'Detail' check (kind in ('Header','Detail')),
  parent_code text references public.siakun_accounts(code) on update cascade,
  normal_balance text not null check (normal_balance in ('Debit','Credit')),
  is_cash_bank boolean not null default false,
  active boolean not null default true,
  sort int not null default 0,
  notes text not null default '',
  created_by text, created_at timestamptz not null default now(),
  updated_by text, updated_at timestamptz not null default now()
);
alter table public.siakun_accounts enable row level security;
create unique index if not exists siakun_accounts_name_uq on public.siakun_accounts (lower(btrim(name)));

create or replace function public.siakun_account_list(p_session_token text)
returns jsonb language plpgsql security definer set search_path to '' as $$
begin
  perform public.siakun_require_session(p_session_token,null);
  return coalesce((select jsonb_agg(to_jsonb(a) order by a.code) from public.siakun_accounts a),'[]'::jsonb);
end;$$;

-- p_code = kode lama (null kalau akun baru)
create or replace function public.siakun_account_save(p_session_token text, p_code text, p_data jsonb)
returns jsonb language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; r public.siakun_accounts;
  v_code text:=btrim(coalesce(p_data->>'code','')); v_name text:=btrim(coalesce(p_data->>'name',''));
  v_kind text:=coalesce(p_data->>'kind','Detail'); v_parent text:=nullif(btrim(coalesce(p_data->>'parent_code','')),'');
  v_nb text:=coalesce(p_data->>'normal_balance',''); v_class smallint; p public.siakun_accounts;
begin
  u:=public.siakun_require_session(p_session_token,array['Admin','Director']);
  if v_code !~ '^[1-9]-[0-9]{5}$' then raise exception 'Account code must use the format X-XXXXX (e.g. 1-11200)'; end if;
  if v_name='' then raise exception 'Account name is required'; end if;
  if v_kind not in ('Header','Detail') then raise exception 'Invalid account type'; end if;
  if v_nb not in ('Debit','Credit') then raise exception 'Invalid normal balance'; end if;
  v_class:=substr(v_code,1,1)::smallint;
  if v_parent is not null then
    select * into p from public.siakun_accounts where code=v_parent;
    if not found or p.kind<>'Header' then raise exception 'Parent must be an existing header account'; end if;
    if p.class<>v_class then raise exception 'Parent must be in the same account class'; end if;
    if v_parent=v_code then raise exception 'An account cannot be its own parent'; end if;
  end if;
  if exists(select 1 from public.siakun_accounts where code=v_code and (p_code is null or code<>p_code)) then
    raise exception 'Account code % already exists', v_code; end if;
  if exists(select 1 from public.siakun_accounts where lower(btrim(name))=lower(v_name) and (p_code is null or code<>p_code)) then
    raise exception 'Account name "%" already exists', v_name; end if;
  if p_code is null then
    insert into public.siakun_accounts(code,name,class,kind,parent_code,normal_balance,is_cash_bank,active,sort,notes,created_by,updated_by)
    values(v_code,v_name,v_class,v_kind,v_parent,v_nb,coalesce((p_data->>'is_cash_bank')::boolean,false),coalesce((p_data->>'active')::boolean,true),
      coalesce((select max(sort) from public.siakun_accounts),0)+10,coalesce(p_data->>'notes',''),u.username,u.username) returning * into r;
  else
    select * into r from public.siakun_accounts where code=p_code for update;
    if not found then raise exception 'Account not found'; end if;
    if v_class<>r.class then raise exception 'Account class (first digit) cannot be changed'; end if;
    if v_kind='Detail' and exists(select 1 from public.siakun_accounts where parent_code=p_code) then
      raise exception 'This header still has sub-accounts, so it cannot become a detail account'; end if;
    update public.siakun_accounts set code=v_code,name=v_name,kind=v_kind,parent_code=v_parent,normal_balance=v_nb,
      is_cash_bank=coalesce((p_data->>'is_cash_bank')::boolean,false),active=coalesce((p_data->>'active')::boolean,true),
      notes=coalesce(p_data->>'notes',''),updated_by=u.username,updated_at=now() where code=p_code returning * into r;
  end if;
  return to_jsonb(r);
end;$$;

create or replace function public.siakun_account_delete(p_session_token text, p_code text)
returns boolean language plpgsql security definer set search_path to '' as $$
begin
  perform public.siakun_require_session(p_session_token,array['Admin','Director']);
  if exists(select 1 from public.siakun_accounts where parent_code=p_code) then
    raise exception 'This header still has sub-accounts. Move or delete them first'; end if;
  delete from public.siakun_accounts where code=p_code;
  return found;
end;$$;

revoke all on function public.siakun_account_list(text), public.siakun_account_save(text,text,jsonb), public.siakun_account_delete(text,text) from public;
grant execute on function public.siakun_account_list(text), public.siakun_account_save(text,text,jsonb), public.siakun_account_delete(text,text) to anon, authenticated;

-- Seed CoA AMS (disetujui Ratu 23 Des 2026). Header dulu supaya parent sudah ada.
insert into public.siakun_accounts(code,name,class,kind,parent_code,normal_balance,is_cash_bank,sort,created_by,updated_by)
select code,name,class,kind,parent_code,nb,cash,sort,'system','system' from (values
('1-10000','Current Assets',1,'Header',null,'Debit',false,10),
('1-11000','Cash & Bank',1,'Header','1-10000','Debit',false,20),
('1-11100','Petty Cash',1,'Detail','1-11000','Debit',true,30),
('1-11200','Bank BSI (IDR)',1,'Detail','1-11000','Debit',true,40),
('1-11300','Bank Mandiri (IDR)',1,'Detail','1-11000','Debit',true,50),
('1-12000','Receivables',1,'Header','1-10000','Debit',false,60),
('1-12100','Accounts Receivable – Trade',1,'Detail','1-12000','Debit',false,70),
('1-12200','Retention Receivable',1,'Detail','1-12000','Debit',false,80),
('1-12300','Contract Assets (Unbilled Revenue)',1,'Detail','1-12000','Debit',false,90),
('1-12400','Employee Advances',1,'Detail','1-12000','Debit',false,100),
('1-12500','Other Receivables',1,'Detail','1-12000','Debit',false,110),
('1-13000','Inventory',1,'Header','1-10000','Debit',false,120),
('1-13100','Inventory – Trading Goods',1,'Detail','1-13000','Debit',false,130),
('1-13200','Inventory – Project Materials',1,'Detail','1-13000','Debit',false,140),
('1-13300','Goods in Transit',1,'Detail','1-13000','Debit',false,150),
('1-14000','Prepayments & Deposits',1,'Header','1-10000','Debit',false,160),
('1-14100','Advances to Suppliers',1,'Detail','1-14000','Debit',false,170),
('1-14200','Prepaid Expenses',1,'Detail','1-14000','Debit',false,180),
('1-14300','Restricted Deposit – Bank Guarantee',1,'Detail','1-14000','Debit',false,190),
('1-15000','Prepaid Taxes',1,'Header','1-10000','Debit',false,200),
('1-15100','VAT In',1,'Detail','1-15000','Debit',false,210),
('1-15200','Prepaid Income Tax Art. 22',1,'Detail','1-15000','Debit',false,220),
('1-15300','Prepaid Income Tax Art. 23',1,'Detail','1-15000','Debit',false,230),
('1-15400','Prepaid Income Tax Art. 25',1,'Detail','1-15000','Debit',false,240),
('1-20000','Non-Current Assets',1,'Header',null,'Debit',false,250),
('1-21100','Office Equipment',1,'Detail','1-20000','Debit',false,260),
('1-21200','Tools & Equipment',1,'Detail','1-20000','Debit',false,270),
('1-21300','Vehicles',1,'Detail','1-20000','Debit',false,280),
('1-21400','Furniture & Fixtures',1,'Detail','1-20000','Debit',false,290),
('1-22100','Accum. Depreciation – Office Equipment',1,'Detail','1-20000','Credit',false,300),
('1-22200','Accum. Depreciation – Tools & Equipment',1,'Detail','1-20000','Credit',false,310),
('1-22300','Accum. Depreciation – Vehicles',1,'Detail','1-20000','Credit',false,320),
('1-22400','Accum. Depreciation – Furniture & Fixtures',1,'Detail','1-20000','Credit',false,330),
('1-23100','Security Deposits',1,'Detail','1-20000','Debit',false,340),
('2-10000','Current Liabilities',2,'Header',null,'Credit',false,350),
('2-11100','Accounts Payable – Trade',2,'Detail','2-10000','Credit',false,360),
('2-11200','Accounts Payable – Subcontractors',2,'Detail','2-10000','Credit',false,370),
('2-11300','Retention Payable',2,'Detail','2-10000','Credit',false,380),
('2-12100','Customer Down Payments',2,'Detail','2-10000','Credit',false,390),
('2-12200','Contract Liabilities (Billings in Excess)',2,'Detail','2-10000','Credit',false,400),
('2-13100','Accrued Expenses',2,'Detail','2-10000','Credit',false,410),
('2-13200','Salaries Payable',2,'Detail','2-10000','Credit',false,420),
('2-13300','BPJS Payable',2,'Detail','2-10000','Credit',false,430),
('2-13400','Commission Payable',2,'Detail','2-10000','Credit',false,440),
('2-13500','Reimbursement Payable – Director',2,'Detail','2-10000','Credit',false,450),
('2-14100','VAT Out',2,'Detail','2-10000','Credit',false,460),
('2-14200','Income Tax Art. 21 Payable',2,'Detail','2-10000','Credit',false,470),
('2-14300','Income Tax Art. 23 Payable',2,'Detail','2-10000','Credit',false,480),
('2-14400','Income Tax Art. 4(2) Payable',2,'Detail','2-10000','Credit',false,490),
('2-14500','Corporate Income Tax Payable (Art. 29)',2,'Detail','2-10000','Credit',false,500),
('2-20000','Non-Current Liabilities',2,'Header',null,'Credit',false,510),
('2-21100','Loan from Director',2,'Detail','2-20000','Credit',false,520),
('2-21200','Employee Benefits Liability',2,'Detail','2-20000','Credit',false,530),
('3-11000','Paid-in Capital',3,'Detail',null,'Credit',false,540),
('3-12000','Retained Earnings',3,'Detail',null,'Credit',false,550),
('3-13000','Current Year Earnings',3,'Detail',null,'Credit',false,560),
('3-14000','Dividends',3,'Detail',null,'Debit',false,570),
('4-11000','Sales – Trading',4,'Detail',null,'Credit',false,580),
('4-12000','Project Revenue',4,'Detail',null,'Credit',false,590),
('4-13000','Service Revenue (Maintenance & Inspection)',4,'Detail',null,'Credit',false,600),
('4-14000','Sales Returns & Discounts',4,'Detail',null,'Debit',false,610),
('5-11000','Cost of Goods Sold – Trading',5,'Detail',null,'Debit',false,620),
('5-12000','Project Costs',5,'Header',null,'Debit',false,630),
('5-12100','Project Materials',5,'Detail','5-12000','Debit',false,640),
('5-12200','Subcontractor Costs',5,'Detail','5-12000','Debit',false,650),
('5-12300','Direct Labour',5,'Detail','5-12000','Debit',false,660),
('5-12400','Freight, Warehouse & Logistics',5,'Detail','5-12000','Debit',false,670),
('5-12500','Site Expenses (Travel, Accommodation, Permits)',5,'Detail','5-12000','Debit',false,680),
('5-13000','Cost of Services',5,'Detail',null,'Debit',false,690),
('6-11000','Salaries & Wages',6,'Detail',null,'Debit',false,700),
('6-11100','Bonus & Holiday Allowance (THR)',6,'Detail',null,'Debit',false,710),
('6-11200','Employee Benefits (BPJS)',6,'Detail',null,'Debit',false,720),
('6-12000','Office Rent',6,'Detail',null,'Debit',false,730),
('6-12100','Utilities, Internet & Phone',6,'Detail',null,'Debit',false,740),
('6-12200','Office Supplies & Printing',6,'Detail',null,'Debit',false,750),
('6-13000','Marketing & Promotion',6,'Detail',null,'Debit',false,760),
('6-13100','Commission Expense',6,'Detail',null,'Debit',false,770),
('6-13200','Entertainment',6,'Detail',null,'Debit',false,780),
('6-14000','Travel & Transportation',6,'Detail',null,'Debit',false,790),
('6-15000','Professional Fees',6,'Detail',null,'Debit',false,800),
('6-15100','Licenses, Permits & Certifications',6,'Detail',null,'Debit',false,810),
('6-16000','Repairs & Maintenance',6,'Detail',null,'Debit',false,820),
('6-17000','Depreciation Expense',6,'Detail',null,'Debit',false,830),
('6-18000','Insurance',6,'Detail',null,'Debit',false,840),
('6-18100','Software & Subscriptions',6,'Detail',null,'Debit',false,850),
('6-19900','Other Operating Expenses',6,'Detail',null,'Debit',false,860),
('7-11000','Interest Income',7,'Detail',null,'Credit',false,870),
('7-12000','Foreign Exchange Gain',7,'Detail',null,'Credit',false,880),
('7-13000','Other Income',7,'Detail',null,'Credit',false,890),
('8-11000','Bank Charges',8,'Detail',null,'Debit',false,900),
('8-12000','Bank Guarantee Fees',8,'Detail',null,'Debit',false,910),
('8-13000','Foreign Exchange Loss',8,'Detail',null,'Debit',false,920),
('8-14000','Other Expenses',8,'Detail',null,'Debit',false,930),
('9-11000','Corporate Income Tax Expense',9,'Detail',null,'Debit',false,940),
('9-12000','Final Income Tax Expense – Art. 4(2)',9,'Detail',null,'Debit',false,950)) v(code,name,class,kind,parent_code,nb,cash,sort)
order by (kind='Detail'), code
on conflict (code) do nothing;
