/* ---------------------------------------------------------------- 1.25: profil wajib, foto profil, ganti email oleh admin */

let regionsPromise = null;
function loadRegions() {
  regionsPromise ??= api('region_list').catch((error) => { regionsPromise = null; throw error; });
  return regionsPromise;
}

/**
 * Formulir profil: jenis kelamin, negara, provinsi & kabupaten/kota.
 * Indonesia memakai daftar resmi (38 provinsi, 514 kab/kota); negara lain diisi bebas.
 * @returns {Promise<{node: HTMLElement, value: () => object}>}
 */
async function profileForm(user = {}) {
  const regions = await loadRegions();
  const genderName = 'gender-' + Math.random().toString(36).slice(2, 8);
  const genderBox = h('div', { class: 'seg gender-seg', role: 'radiogroup', 'aria-label': 'Jenis kelamin' });
  let gender = user.gender || '';
  const paintGender = () => genderBox.replaceChildren(...Object.entries(regions.genders).map(([value, label]) => {
    const b = h('button', { type: 'button', role: 'radio', name: genderName, 'aria-checked': String(gender === value), class: gender === value ? 'is-active' : '' },
      icon(value === 'male' ? 'mars' : 'venus'), ' ', label);
    b.addEventListener('click', () => { gender = value; paintGender(); });
    return b;
  }));
  paintGender();

  const country = selectEl([['', 'Pilih negara…'], ...regions.countries], user.country || 'ID', { 'aria-label': 'Negara tinggal', autocomplete: 'country' });
  const province = selectEl([['', 'Pilih provinsi…'], ...regions.provinces.map((p) => [p.code, p.name])], user.province_code || '', { 'aria-label': 'Provinsi' });
  const city = selectEl([['', 'Pilih kabupaten/kota…']], '', { 'aria-label': 'Kabupaten/kota', disabled: true });
  const provinceText = input('text', { maxlength: 100, value: user.country && user.country !== 'ID' ? user.province || '' : '', placeholder: 'mis. Selangor', autocomplete: 'address-level1' });
  const cityText = input('text', { maxlength: 120, value: user.country && user.country !== 'ID' ? user.city || '' : '', placeholder: 'mis. Shah Alam', autocomplete: 'address-level2' });

  const fillCities = (selected = '') => {
    const p = regions.provinces.find((x) => x.code === province.value);
    city.replaceChildren(...[['', p ? 'Pilih kabupaten/kota…' : 'Pilih provinsi dulu'], ...(p ? p.cities : [])].map(([v, l]) => h('option', { value: v, text: l })));
    city.disabled = !p;
    city.value = p && p.cities.some(([c]) => c === selected) ? selected : '';
  };
  fillCities(user.province_code ? user.city_code || '' : '');
  province.addEventListener('change', () => fillCities());

  const idFields = h('div', { class: 'grid cols-2 profile-grid' }, field('Provinsi', province), field('Kabupaten/kota', city));
  const otherFields = h('div', { class: 'grid cols-2 profile-grid' }, field('Provinsi/negara bagian', provinceText), field('Kota/kabupaten', cityText));
  const sync = () => { const isId = country.value === 'ID'; idFields.hidden = !isId; otherFields.hidden = isId || !country.value; };
  country.addEventListener('change', sync);
  sync();

  const node = h('div', { class: 'stack profile-form' },
    h('div', { class: 'field' }, h('span', { text: 'Jenis kelamin' }), genderBox),
    field('Negara tempat tinggal', country),
    idFields, otherFields);
  return {
    node,
    value: () => (country.value === 'ID'
      ? { gender, country: 'ID', province_code: province.value, city_code: city.value }
      : { gender, country: country.value, province: provinceText.value, city: cityText.value }),
  };
}

/** Layar wajib isi profil setelah mendaftar (email maupun Google). */
async function showProfileGate() {
  chatUI = null;
  adminUI = null;
  document.title = 'Lengkapi profil · ' + appName();
  const body = h('div', { class: 'stack' }, skeletonRows(3));
  appRoot.replaceChildren(h('div', { class: 'gate-page' }, h('div', { class: 'card card-pad gate-card stack' },
    h('div', { class: 'gate-head' }, h('span', { class: 'logo-mark' }, icon('id-card')),
      h('div', null, h('h1', { text: 'Lengkapi profil Anda' }), h('p', { class: 'muted', text: 'Satu langkah lagi sebelum memakai ' + appName() + '. Data ini wajib dan bisa diubah kapan saja di Pengaturan akun.' }))),
    body)));
  let form;
  try {
    form = await profileForm(state.user);
  } catch (error) {
    body.replaceChildren(callout('danger', 'circle-exclamation', 'Gagal memuat data wilayah', error.message), btn('Coba lagi', { icon: 'rotate-right', onClick: showProfileGate }));
    return;
  }
  const photo = avatarEditor({ compact: true });
  const save = btn('Simpan & lanjutkan', { icon: 'arrow-right', class: 'primary block', onClick: async () => {
    const r = await api('profile_update', form.value());
    state.user = { ...state.user, ...r.user };
    toast('Profil tersimpan. Selamat datang!', 'success');
    await renderRoute();
  } });
  body.replaceChildren(photo, form.node, save,
    h('div', { class: 'row between gate-foot' }, h('small', { class: 'muted', text: 'Masuk sebagai ' + state.user.email }), btn('Keluar', { icon: 'right-from-bracket', class: 'ghost sm', onClick: logout })));
}

/** Pengunggah foto profil (dipakai di layar wajib & Pengaturan akun). */
function avatarEditor({ compact = false } = {}) {
  const wrap = h('div', { class: 'avatar-editor' + (compact ? ' compact' : '') });
  const file = input('file', { accept: 'image/jpeg,image/png,image/webp', hidden: true, 'aria-label': 'Pilih foto profil' });
  const paint = () => {
    const has = Boolean(state.user.avatar_url);
    wrap.replaceChildren(file, avatar(state.user.email, 'xl', state.user.avatar_url),
      h('div', { class: 'stack xs' },
        compact ? h('strong', { text: 'Foto profil (opsional)' }) : null,
        h('small', { class: 'muted', text: 'JPG, PNG, atau WebP, maks. 5 MB. Dipotong persegi otomatis.' }),
        h('div', { class: 'row wrap' },
          btn(has ? 'Ganti foto' : 'Unggah foto', { icon: 'camera', class: 'sm', onClick: () => file.click() }),
          has ? btn('Hapus', { icon: 'trash-can', class: 'sm danger-ghost', onClick: async () => {
            const r = await api('avatar_delete');
            state.user = { ...state.user, ...r.user };
            paint();
            refreshUserAvatars();
          } }) : null)));
  };
  file.addEventListener('change', async () => {
    const f = file.files[0];
    file.value = '';
    if (!f) return;
    if (f.size > 5 * 1024 * 1024) return toast('Ukuran foto maksimal 5 MB.', 'error');
    const data = new FormData();
    data.append('avatar', f, f.name);
    try {
      wrap.classList.add('is-busy');
      const response = await fetch('?action=avatar_upload', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': state.csrf }, body: data });
      const r = await parseApiResponse(response);
      state.user = { ...state.user, ...r.user };
      toast('Foto profil diperbarui.', 'success');
      paint();
      refreshUserAvatars();
    } catch (error) { reportError(error); } finally { wrap.classList.remove('is-busy'); }
  });
  paint();
  return wrap;
}

/** Perbarui avatar milik sendiri yang sedang tampil (sidebar chat, nav admin). */
function refreshUserAvatars() {
  document.querySelectorAll('[data-self-avatar]').forEach((el) => {
    const size = ['sm', 'lg', 'xl'].find((s) => el.classList.contains(s)) || '';
    const fresh = avatar(state.user.email, size, state.user.avatar_url);
    fresh.dataset.selfAvatar = '1';
    el.replaceWith(fresh);
  });
}
function selfAvatar(size = '') {
  const node = avatar(state.user.email, size, state.user.avatar_url);
  node.dataset.selfAvatar = '1';
  return node;
}

/** Kartu "Data diri" di Pengaturan akun → Profil. */
async function profileDetailsCard() {
  const form = await profileForm(state.user);
  return card('Data diri', 'Wajib diisi. Dipakai untuk statistik layanan dan tidak ditampilkan ke pengguna lain.', h('div', { class: 'stack' },
    form.node,
    h('div', null, btn('Simpan data diri', { icon: 'floppy-disk', class: 'primary', onClick: async () => {
      const r = await api('profile_update', form.value());
      state.user = { ...state.user, ...r.user };
      toast('Data diri disimpan.', 'success');
    } }))));
}

/** Admin: ganti email pengguna (pengguna sendiri tidak dapat mengganti email). */
function adminEmailDialog(u, onDone) {
  const email = input('email', { value: u.email, maxlength: 190, autocomplete: 'off' });
  const pw = passwordInput({ autocomplete: 'current-password', placeholder: 'Kata sandi admin Anda' });
  openModal({
    title: 'Ganti email pengguna', icon: 'envelope', desc: 'Email lama: ' + u.email,
    body: [field('Email baru', email, 'Status verifikasi email diulang. Pemberitahuan dikirim ke email lama dan baru (bila email aktif).'), field('Konfirmasi kata sandi Anda', pw)],
    actions: [{ label: 'Batal', class: 'ghost' }, { label: 'Ganti email', icon: 'floppy-disk', class: 'primary', submit: true, onClick: async () => {
      const r = await api('admin_user_email', { id: u.id, email: email.value, password: pw.input.value });
      toast('Email diganti menjadi ' + r.email + '.', 'success');
      onDone?.(r.email);
    } }],
  });
}
