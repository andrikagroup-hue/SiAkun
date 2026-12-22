-- Lengkapi data kontak dari dokumen di Drive (22 Des 2026). Hanya isi yang kosong.
update public.siakun_contacts set
  name='PT Teknologi Digital Terpadu',
  npwp='0045451515063000',
  address='Gedung The East Building Lantai 27 Unit 7, Jl. Doktor Ide Anak Agung Gde Agung No. 1, RT 005 RW 002, Kuningan Timur, Setiabudi, Jakarta Selatan, DKI Jakarta 12950',
  pics='[{"name":"Mrs. Andi Risda","title":"","phone":"","email":"andi.risda@tdt-tech.co.id"},{"name":"Dewi Judithya","title":"Finance (invoice)","phone":"","email":"finance@tdt-tech.co.id"}]'::jsonb,
  notes='TDT = TNI. Q-190 (Watermist) dulu ditujukan ke nama PT Telinco Networks Indonesia. PO TDT-PRO-000550. Invoice ke finance@tdt-tech.co.id, cc prolog.list@tdt-tech.co.id.',
  updated_at=now()
where name='PT TELINCO NETWORKS INDONESIA';
update public.siakun_contacts set
  npwp='032670812085000',
  address='Pergudangan Arcadia Blok G.1 No. 22, Kavling DPR Griya Pinang Asri No. 226, Kel. Nerogtog, Kec. Pinang, Kota Tangerang, Banten 15145',
  notes='Telp kantor 021-3892 4051. TOP 90 hari setelah invoice diterima (PO/CRT/2026/XI/751). Penerimaan invoice Kamis 13.30–16.30: Invoice, Faktur Pajak 2 lembar, DO asli, BTB, copy PO.',
  updated_at=now()
where name='PT Cakra Raya Teknologi';
update public.siakun_contacts set
  pics=jsonb_set(jsonb_set(pics,'{0,name}','"Bapak Deny Primadani"'),'{0,title}','"Direktur"'),
  notes='Pengiriman ke Bojonegoro, Jawa Timur.',
  updated_at=now()
where name='CV Bojonegoro Jaga Nusantara';
select name, npwp, left(address,40) a from public.siakun_contacts
where name in ('PT Teknologi Digital Terpadu','PT Cakra Raya Teknologi','CV Bojonegoro Jaga Nusantara');
