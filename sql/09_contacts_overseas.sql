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


update public.siakun_contacts
   set pics = jsonb_set(jsonb_set(pics,'{0,phone}','"+62 851-8935-5018"'),'{0,email}','"bjn.jaganusantara@gmail.com"')
 where name = 'CV Bojonegoro Jaga Nusantara';
update public.siakun_contacts
   set pics = jsonb_set(pics,'{0,email}','"rsh@areneservices.com"')
 where name = 'Arene Services Pte Ltd';
select name, tax_status, pics from public.siakun_contacts
 where name in ('CV Bojonegoro Jaga Nusantara','Arene Services Pte Ltd');
