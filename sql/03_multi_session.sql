-- Izinkan login di beberapa tempat sekaligus + sesi diperpanjang otomatis selama dipakai (dijalankan 6 Des 2026)
do $do$
declare d text; f text;
begin
  foreach f in array array['public.siakun_login','public.siakun_google_login','public.siakun_google_register','public.siakun_register_password'] loop
    d:=pg_get_functiondef(f::regproc);
    d:=replace(d,'where username=u.username or expires_at<=now()','where expires_at<=now()');
    execute d;
  end loop;
  d:=pg_get_functiondef('public.siakun_require_session'::regproc);
  if position('expires_at=greatest' in d)=0 then
    d:=replace(d,'set last_seen_at=now() where','set last_seen_at=now(), expires_at=greatest(expires_at, now()+interval ''12 hours'') where');
    execute d;
  end if;
end $do$;

-- Revisi ingat status sebelumnya; batal revisi mengembalikan status persis seperti semula
do $do$ declare d text; begin
  d:=pg_get_functiondef('public.siakun_q_revise'::regproc);
  d:=replace(d,'jsonb_set(o.data,''{date}'',to_jsonb(d::text))','jsonb_set(jsonb_set(o.data,''{date}'',to_jsonb(d::text)),''{_prev_status}'',to_jsonb(o.status))');
  execute d;
  d:=pg_get_functiondef('public.siakun_q_delete'::regproc);
  d:=replace(d,'set status=''Terkirim'' where','set status=coalesce(nullif(r.data->>''_prev_status'',''''),''Terkirim'') where');
  execute d;
end $do$;
