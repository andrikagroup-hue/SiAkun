-- Telepon PIC dari Google Contacts andrikagroup@gmail.com (22 Des 2026)
update public.siakun_contacts set
  pics='[{"name":"Mrs. Andi Risda","title":"","phone":"+62 878-8655-6411","email":"andi.risda@tdt-tech.co.id"},{"name":"Dewi Judithya","title":"Finance (invoice)","phone":"+62 896-5594-0992","email":"finance@tdt-tech.co.id"},{"name":"Dudi","title":"Finance","phone":"+62 811-164-200","email":""}]'::jsonb,
  updated_at=now()
where name='PT Teknologi Digital Terpadu';
update public.siakun_contacts set
  pics=jsonb_set(pics,'{0,phone}','"+62 812-8708-9874"'), updated_at=now()
where name='PT RIYA PASIFIK NABATI';
