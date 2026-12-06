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
