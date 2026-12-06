-- Status quotation: Diterima -> Menang, Ditolak -> Kalah
do $do$ declare d text; begin
  d:=pg_get_functiondef('public.siakun_q_set_status'::regproc);
  d:=replace(d,'(''Draft'',''Terkirim'',''Diterima'',''Ditolak'',''Batal'')','(''Draft'',''Terkirim'',''Menang'',''Kalah'',''Batal'')');
  execute d;
end $do$;
update public.siakun_quotations set status='Menang' where status='Diterima';
update public.siakun_quotations set status='Kalah' where status='Ditolak';
update public.siakun_quotations set data=jsonb_set(data,'{_prev_status}',to_jsonb(case data->>'_prev_status' when 'Diterima' then 'Menang' else 'Kalah' end))
  where data->>'_prev_status' in ('Diterima','Ditolak');
select status, count(*) from public.siakun_quotations group by status;
