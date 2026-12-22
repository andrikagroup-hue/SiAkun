-- Tambah TTD & cap ke quotation yang sudah terkunci (Sent/Won/Lost) tanpa mengubah isinya.
-- Hanya Admin/Director. TTD diambil dari kode sales quotation itu, cap dari cap perusahaan.
create or replace function public.siakun_q_sign(p_session_token text, p_id uuid)
returns jsonb language plpgsql security definer set search_path to '' as $$
declare u public.siakun_app_users; r public.siakun_quotations; v_sig text; v_stamp text;
begin
  u:=public.siakun_require_session(p_session_token,array['Admin','Director']);
  select * into r from public.siakun_quotations where id=p_id for update;
  if not found then raise exception 'Quotation tidak ditemukan'; end if;
  if r.status in ('Direvisi','Batal') then raise exception 'Quotation ini sudah tidak aktif'; end if;
  select signature into v_sig from public.siakun_signers where code=r.sales_code;
  select value into v_stamp from public.siakun_settings where key='company_stamp';
  if coalesce(v_sig,'')='' then raise exception 'TTD untuk kode % belum ada', r.sales_code; end if;
  if coalesce(v_stamp,'')='' then raise exception 'Cap perusahaan belum ada'; end if;
  update public.siakun_quotations set data=jsonb_set(data,'{signer}',
      coalesce(data->'signer','{}'::jsonb)||jsonb_build_object('sig',v_sig,'show_sig',true,'stamp',v_stamp,'show_stamp',true,
        'signed_by',u.username,'signed_at',to_char(now() at time zone 'Asia/Jakarta','YYYY-MM-DD HH24:MI')))
  where id=p_id returning * into r;
  return jsonb_build_object('id',r.id,'number',r.number,'data',r.data);
end;$$;
revoke all on function public.siakun_q_sign(text,uuid) from public;
grant execute on function public.siakun_q_sign(text,uuid) to anon, authenticated;
