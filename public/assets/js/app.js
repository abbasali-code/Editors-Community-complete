'use strict';

const root = document.querySelector('#app');
const apiState = document.querySelector('#apiState');
const userChip = document.querySelector('#userChip');
const logoutButton = document.querySelector('#logoutButton');
const toast = document.querySelector('#toast');

const state = {
  csrf: '', user: null, profile: null, professions: [], view: 'overview',
  authTab: 'login', orderId: null, orderOffers: [], conversationId: null, messages: [],
  data: {
    orders: [], openOrders: [], offers: [], projects: [], conversations: [],
    notifications: [], unread: 0, applications: [], payments: [], pendingMedia: [],
    ownMedia: [], analytics: null
  }
};
const roles = { editor: 'ادیتور', employer: 'کارفرما', admin: 'مدیر' };
const statuses = {
  pending:'در انتظار بررسی', active:'فعال', rejected:'ردشده', open:'باز',
  assigned:'تخصیص‌یافته', in_progress:'در حال انجام', delivered:'تحویل‌شده',
  completed:'تکمیل‌شده', cancelled:'لغوشده', disputed:'در حال بررسی اختلاف',
  accepted:'پذیرفته‌شده', submitted:'ارسال‌شده', approved:'تأییدشده',
  clean:'تأیید فایل', blocked:'مسدود', locked:'قفل‌شده', released:'آزادشده'
};
function esc(value) {
  return String(value == null ? '' : value).replaceAll('&','&amp;').replaceAll('<','&lt;')
    .replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#039;');
}
function statusName(value) { return statuses[value] || value || 'نامشخص'; }
function statusClass(value) {
  if (['active','completed','accepted','approved','clean','released'].includes(value)) return 'success';
  if (['pending','submitted','assigned','in_progress','delivered','locked'].includes(value)) return 'warning';
  if (['rejected','cancelled','disputed','blocked'].includes(value)) return 'danger';
  return '';
}
function money(value) {
  if (value === null || value === undefined || value === '') return 'تعیین نشده';
  const n = Number(value);
  return Number.isFinite(n) ? new Intl.NumberFormat('fa-IR',{maximumFractionDigits:2}).format(n) + ' ریال' : esc(value);
}
function dateText(value) {
  if (!value) return '—';
  const normalized = String(value).includes('T') ? String(value) : String(value).replace(' ','T') + 'Z';
  const date = new Date(normalized);
  return Number.isNaN(date.getTime()) ? esc(value) :
    new Intl.DateTimeFormat('fa-IR',{dateStyle:'medium',timeStyle:'short'}).format(date);
}
function notify(text,type) {
  toast.textContent = text;
  toast.className = 'toast visible' + (type ? ' ' + type : '');
  clearTimeout(notify.timer);
  notify.timer = setTimeout(function(){ toast.className='toast'; },4200);
}
function loading(text) {
  root.innerHTML = '<div class="initial-loading"><span class="loading-mark"></span><p>' + esc(text || 'در حال بارگذاری…') + '</p></div>';
}
async function api(path,options) {
  const opts = options || {};
  const method = opts.method || 'GET';
  const headers = { Accept:'application/json' };
  const fetchOptions = { method:method,headers:headers,credentials:'same-origin',cache:'no-store' };
  if (method !== 'GET') {
    headers['X-CSRF-Token'] = state.csrf;
    if (opts.formData) fetchOptions.body = opts.formData;
    else {
      headers['Content-Type'] = 'application/json';
      fetchOptions.body = JSON.stringify(opts.body || {});
    }
  }
  const response = await fetch('/api/v1' + path,fetchOptions);
  let payload = {};
  try { payload = await response.json(); } catch { payload = {}; }
  if (!response.ok) {
    const error = new Error(payload && payload.error && payload.error.message ? payload.error.message : 'درخواست انجام نشد.');
    error.status = response.status;
    throw error;
  }
  return payload.data || {};
}
async function refreshSession() {
  const result = await api('/session');
  state.csrf = result.csrf_token || '';
  return result;
}
async function uploadPrivate(file,purpose) {
  const data = new FormData();
  data.append('file',file);
  data.append('purpose',purpose);
  const result = await api('/media/upload',{method:'POST',formData:data});
  return result.media;
}
function selectedProfessions(form) {
  return Array.from(form.querySelectorAll('input[name="profession_ids[]"]:checked'))
    .map(function(item){ return Number(item.value); });
}
function professionOptions() {
  if (!state.professions.length) return '<div class="notice warning">فهرست تخصص‌ها بارگذاری نشده است.</div>';
  return state.professions.map(function(item){
    return '<label class="choice"><input type="checkbox" name="profession_ids[]" value="' + Number(item.id) + '"><span>' +
      esc(item.title_fa) + '</span></label>';
  }).join('');
}
function ownMediaOptions(purpose,name,multiple) {
  const available = state.data.ownMedia.filter(function(item){
    return item.purpose === purpose && item.scan_status === 'clean';
  });
  const options = available.map(function(item){
    return '<option value="' + Number(item.id) + '">' + esc(item.original_name) + ' · ' + esc(item.mime_type) + '</option>';
  }).join('');
  return '<select name="' + name + '"' + (multiple ? ' multiple size="3"' : '') + '>' +
    (multiple ? '' : '<option value="">انتخاب فایل تأییدشده…</option>') + options + '</select>' +
    (available.length ? '' : '<span class="form-hint">فایل تأییدشده‌ای ندارید؛ ابتدا فایل را بارگذاری کنید.</span>');
}
function pendingNote(purpose) {
  const rows = state.data.ownMedia.filter(function(item){
    return item.purpose === purpose && item.scan_status === 'pending';
  });
  return rows.length ? '<div class="notice warning spaced-top-sm">در انتظار بررسی: ' +
    rows.map(function(item){ return esc(item.original_name) + ' (#' + Number(item.id) + ')'; }).join('، ') +
    '. پس از تأیید مدیر در فهرست ظاهر می‌شود.</div>' : '';
}

function renderAuth() {
  userChip.hidden = true;
  logoutButton.hidden = true;
  root.innerHTML = '<section class="auth-wrap"><div class="auth-intro"><p class="eyebrow">EDITORS COMMUNITY</p>' +
    '<h1>همکاری حرفه‌ای،<br>از ایده تا خروجی نهایی</h1>' +
    '<p>کارفرما سفارش ثبت می‌کند، ادیتورها پیشنهاد قیمت و زمان می‌فرستند و بعد از پذیرش پیشنهاد، پروژه و گفت‌وگو در یک فضای مشترک مدیریت می‌شود.</p>' +
    '<div class="auth-points"><div class="auth-point"><span>۱</span> ثبت و مدیریت سفارش</div><div class="auth-point"><span>۲</span> انتخاب ادیتور</div>' +
    '<div class="auth-point"><span>۳</span> چت و تبادل فایل</div><div class="auth-point"><span>۴</span> رسید و تحویل امن</div></div></div>' +
    '<section class="auth-card"><div class="auth-tabs">' +
    '<button class="auth-tab ' + (state.authTab==='login'?'active':'') + '" data-action="auth-tab" data-tab="login" type="button">ورود</button>' +
    '<button class="auth-tab ' + (state.authTab==='register'?'active':'') + '" data-action="auth-tab" data-tab="register" type="button">ساخت حساب</button></div>' +
    (state.authTab==='login' ? renderLogin() : renderRegister()) + '</section></section>';
}
function renderLogin() {
  return '<h2>ورود به حساب</h2><p class="muted">با نام کاربری، ایمیل یا شماره تماس وارد شو.</p>' +
    '<form data-form="login" class="form-grid"><div class="form-field full"><label>نام کاربری / ایمیل / تلفن</label><input name="identifier" autocomplete="username" required></div>' +
    '<div class="form-field full"><label>رمز عبور</label><input name="password" type="password" autocomplete="current-password" required></div>' +
    '<div class="form-actions"><button class="button" type="submit">ورود به انجمن</button></div></form>';
}
function renderRegister() {
  return '<h2>ساخت حساب جدید</h2><p class="muted">درخواست کارفرمایی پس از بررسی مدیر فعال می‌شود.</p>' +
    '<form data-form="register" class="form-grid"><div class="form-field full"><span class="field-label">نوع حساب</span><div class="role-choice">' +
    '<label><input type="radio" name="role" value="editor" checked> ادیتور</label><label><input type="radio" name="role" value="employer"> کارفرما</label></div></div>' +
    '<div class="form-field"><label>نام نمایشی</label><input name="display_name" minlength="2" maxlength="100" required></div>' +
    '<div class="form-field"><label>نام کاربری انگلیسی</label><input name="username" minlength="3" maxlength="40" pattern="[A-Za-z0-9._-]+" required></div>' +
    '<div class="form-field"><label>ایمیل (اختیاری)</label><input name="email" type="email"></div><div class="form-field"><label>شماره تماس (اختیاری)</label><input name="phone" type="tel"></div>' +
    '<div class="form-field"><label>رمز عبور</label><input name="password" type="password" minlength="12" maxlength="72" required></div>' +
    '<div class="form-field"><label>تکرار رمز عبور</label><input name="password_confirmation" type="password" minlength="12" maxlength="72" required></div>' +
    '<div id="editorRegisterFields" class="form-field full"><label>شهر</label><input name="city" maxlength="100"><div class="divider"></div>' +
    '<span class="field-label">تخصص‌ها (حداکثر ۴ مورد)</span><div class="choice-grid">' + professionOptions() + '</div></div>' +
    '<div id="employerRegisterFields" class="form-field full" hidden><label>نام و نام خانوادگی</label><input name="full_name" maxlength="120"><div class="form-grid">' +
    '<div class="form-field"><label>شهر</label><input name="employer_city" maxlength="100"></div><div class="form-field"><label>روش ارتباطی</label>' +
    '<select name="contact_channel"><option value="phone">تلفن</option><option value="rubika">روبیکا</option><option value="eitaa">ایتا</option><option value="telegram">تلگرام</option><option value="email">ایمیل</option><option value="other">سایر</option></select></div>' +
    '<div class="form-field full"><label>شناسه یا شماره ارتباطی</label><input name="contact_value" maxlength="190"></div>' +
    '<div class="form-field full"><label>توضیحات تکمیلی (اختیاری)</label><textarea name="description" maxlength="4000"></textarea></div></div></div>' +
    '<div class="form-actions"><button class="button" type="submit">ثبت‌نام</button><span class="form-hint">رمز عبور حداقل ۱۲ نویسه داشته باشد.</span></div></form>';
}

function pageItems() {
  const list = [['overview','نمای کلی','⌂'],['orders','سفارش‌ها','▤'],['projects','پروژه‌ها','◇'],
    ['chat','گفت‌وگوها','▧'],['notifications','اعلان‌ها','♧'],['profile','پروفایل','◎']];
  if (state.user.role==='admin') list.splice(1,0,['admin','مدیریت سامانه','⚙']);
  return list;
}
function pageTitle() {
  return {overview:'نمای کلی',orders:'مدیریت سفارش‌ها',projects:'پروژه‌های من',chat:'گفت‌وگوها',
    notifications:'اعلان‌ها',profile:'پروفایل من',admin:'مدیریت سامانه'}[state.view] || 'پنل کاربری';
}
function pageDescription() {
  return {
    overview:'خلاصه‌ای از فعالیت‌ها و وضعیت حساب شما.',
    orders:state.user.role==='editor'?'سفارش‌های متناسب با تخصص‌ها و پیشنهادهای ثبت‌شده.':'ثبت سفارش جدید، بررسی پیشنهادها و لغو سفارش‌های باز.',
    projects:'وضعیت اجرا، پرداخت، تحویل فایل و تکمیل پروژه را دنبال کنید.',
    chat:'گفت‌وگوی خصوصی پروژه‌ها و تبادل فایل با طرف مقابل.',
    notifications:'رویدادهای مهم حساب، سفارش‌ها و پروژه‌ها.',
    profile:'اطلاعات حساب و تخصص‌های ثبت‌شده.',
    admin:'بررسی درخواست‌ها، فایل‌های ارسالی و رسیدهای پرداخت.'
  }[state.view] || '';
}
function render() {
  if (!state.user) return renderAuth();
  userChip.hidden = false;
  userChip.textContent = state.user.display_name + ' · ' + (roles[state.user.role] || '');
  logoutButton.hidden = false;
  const nav = pageItems().map(function(item){
    const count = item[0]==='notifications' && state.data.unread
      ? '<span class="nav-count">' + state.data.unread + '</span>' : '';
    return '<button class="nav-button ' + (state.view===item[0]?'active':'') + '" type="button" data-action="navigate" data-view="' +
      item[0] + '"><span class="nav-icon">' + item[2] + '</span><span>' + item[1] + '</span>' + count + '</button>';
  }).join('');
  root.innerHTML = '<div class="dashboard"><aside class="sidebar"><p class="side-label">فضای کاری شما</p><nav class="nav-list" aria-label="بخش‌های پنل">' +
    nav + '</nav><div class="divider"></div><p class="side-label">حساب کاربری</p><div class="small muted">' + esc(state.user.username) + '</div></aside>' +
    '<section class="dashboard-main"><div class="page-heading"><div><p class="eyebrow">پنل ' + esc(roles[state.user.role]) + '</p><h1 class="page-title">' +
    esc(pageTitle()) + '</h1><p class="page-description">' + esc(pageDescription()) + '</p></div><button class="button button-quiet button-small" data-action="refresh" type="button">↻ تازه‌سازی</button></div>' +
    renderPage() + '</section></div>';
}
function renderPage() {
  if (state.view==='orders') return renderOrders();
  if (state.view==='projects') return renderProjects();
  if (state.view==='chat') return renderChat();
  if (state.view==='notifications') return renderNotifications();
  if (state.view==='profile') return renderProfile();
  if (state.view==='admin' && state.user.role==='admin') return renderAdmin();
  return renderOverview();
}
function metric(label,value,hint) {
  return '<div class="metric-card"><span class="metric-label">' + esc(label) + '</span><strong class="metric-value">' + esc(value) +
    '</strong><span class="metric-hint">' + esc(hint || '') + '</span></div>';
}
function renderOverview() {
  const active = state.data.projects.filter(function(p){return !['completed','cancelled'].includes(p.status);}).length;
  let cards,quick;
  if (state.user.role==='editor') {
    cards = metric('سفارش‌های مناسب من',state.data.openOrders.length,'قابل بررسی و پیشنهاد') +
      metric('پیشنهادهای من',state.data.offers.length,'همه وضعیت‌ها') + metric('پروژه‌های فعال',active,'در جریان همکاری') +
      metric('اعلان خوانده‌نشده',state.data.unread,'رویدادهای جدید');
    quick = '<div class="panel"><div class="panel-header"><h2>شروع سریع</h2></div><p class="metric-note">سفارش‌های مرتبط را بررسی کن و برای آن‌ها قیمت و زمان پیشنهاد بده.</p>' +
      '<div class="button-row"><button class="button" data-action="navigate" data-view="orders">دیدن سفارش‌ها</button><button class="button button-quiet" data-action="navigate" data-view="projects">پروژه‌های من</button></div></div>';
  } else if (state.user.role==='employer') {
    cards = metric('سفارش‌های من',state.data.orders.length,'باز و بسته') + metric('پروژه‌های فعال',active,'در جریان همکاری') +
      metric('گفت‌وگوها',state.data.conversations.length,'پروژه‌های پذیرفته‌شده') + metric('اعلان خوانده‌نشده',state.data.unread,'رویدادهای جدید');
    quick = '<div class="panel"><div class="panel-header"><h2>ثبت سفارش جدید</h2></div><p class="metric-note">شرح، بودجه و تخصص موردنیاز را مشخص کن تا ادیتورها پیشنهاد بدهند.</p>' +
      '<button class="button" data-action="navigate" data-view="orders">مدیریت سفارش‌ها</button></div>';
  } else {
    const m=state.data.analytics && state.data.analytics.metrics ? state.data.analytics.metrics : {};
    cards = metric('درخواست کارفرمایی',state.data.applications.length,'در انتظار بررسی') + metric('رسید پرداخت',state.data.payments.length,'در انتظار بررسی') +
      metric('فایل‌های قرنطینه',state.data.pendingMedia.length,'نیازمند بررسی مدیر') + metric('پروژه‌های تکمیل‌شده',m.projects_completed||0,'۳۰ روز اخیر');
    quick = '<div class="panel"><div class="panel-header"><h2>صف بررسی مدیر</h2></div><p class="metric-note">رسیدها و فایل‌ها را بررسی کن. تأیید فایل فعلاً دستی است و جایگزین اسکن خودکار بدافزار نیست.</p>' +
      '<button class="button" data-action="navigate" data-view="admin">رفتن به مدیریت</button></div>';
  }
  const recent = state.data.notifications.slice(0,3);
  const recentHtml = recent.length ? recent.map(function(n){return '<div><strong class="small">' + esc(n.title) + '</strong><p class="muted small">' + esc(n.body) + '</p></div>';}).join('<div class="divider"></div>') :
    '<div class="empty-state">اعلان تازه‌ای وجود ندارد.</div>';
  return '<div class="card-grid">' + cards + '</div>' + quick + '<div class="content-grid spaced-top"><div class="panel"><div class="panel-header"><h2>وضعیت حساب</h2>' +
    '<span class="pill ' + statusClass(state.user.status) + '">' + esc(statusName(state.user.status)) + '</span></div><p class="metric-note">سلام ' + esc(state.user.display_name) +
    '؛ فعالیت‌ها و اعلان‌ها را از همین پنل پیگیری کن.</p></div><div class="panel"><div class="panel-header"><h2>آخرین اعلان‌ها</h2>' +
    '<button class="text-button" data-action="navigate" data-view="notifications">مشاهده همه</button></div>' + recentHtml + '</div></div>';
}
function renderOrderCard(order,editor) {
  const budget=(order.budget_min?money(order.budget_min):'—')+' تا '+(order.budget_max?money(order.budget_max):'—');
  const meta='<div class="item-meta"><span>کد: '+esc(order.public_code)+'</span><span>بودجه: '+budget+'</span><span>مدت: '+esc(order.duration_days||'تعیین نشده')+' روز</span><span>'+esc(dateText(order.created_at))+'</span></div>';
  let controls='';
  if (editor) {
    const previous=state.data.offers.find(function(o){return Number(o.order_id)===Number(order.id);});
    controls=previous?'<div class="notice warning">برای این سفارش قبلاً پیشنهاد ثبت کرده‌اید: '+money(previous.price)+' · '+esc(previous.duration_days)+' روز · '+esc(statusName(previous.status))+'</div>':
      '<form data-form="offer" data-order-id="'+Number(order.id)+'" class="form-grid"><div class="form-field"><label>قیمت پیشنهادی (ریال)</label><input name="price" type="number" min="1" step="0.01" required></div>' +
      '<div class="form-field"><label>زمان انجام (روز)</label><input name="duration_days" type="number" min="1" max="3650" required></div><div class="form-field full"><label>پیام (اختیاری)</label><textarea name="message" maxlength="2000"></textarea></div>' +
      '<div class="form-actions"><button class="button button-small" type="submit">ثبت پیشنهاد</button></div></form>';
  } else {
    controls='<div class="button-row"><button class="button button-quiet button-small" data-action="load-offers" data-id="'+Number(order.id)+'">مشاهده پیشنهادها</button>' +
      (order.status==='open'?'<button class="button button-danger button-small" data-action="cancel-order" data-id="'+Number(order.id)+'">لغو سفارش</button>':'') +
      '<span class="pill '+statusClass(order.status)+'">'+esc(statusName(order.status))+'</span></div>';
  }
  return '<article class="item-card"><h3>'+esc(order.title)+'</h3><p>'+esc(order.description||'')+'</p>'+meta+controls+'</article>';
}
function renderOrders() {
  if (state.user.role==='editor') {
    return '<div class="panel"><div class="panel-header"><h2>سفارش‌های مرتبط با تخصص من</h2><span class="pill">'+state.data.openOrders.length+' سفارش</span></div>' +
      (state.data.openOrders.length?'<div class="stack">'+state.data.openOrders.map(function(o){return renderOrderCard(o,true);}).join('')+'</div>':'<div class="empty-state">سفارش بازی برای تخصص‌های شما وجود ندارد.</div>') +
      '</div><div class="panel"><div class="panel-header"><h2>پیشنهادهای ثبت‌شده</h2></div>' +
      (state.data.offers.length?'<div class="stack">'+state.data.offers.map(function(o){return '<article class="item-card"><h3>'+esc(o.order_title)+'</h3><div class="item-meta"><span>'+money(o.price)+'</span><span>'+esc(o.duration_days)+' روز</span><span class="pill '+statusClass(o.status)+'">'+esc(statusName(o.status))+'</span></div><p>'+esc(o.message||'بدون توضیح')+'</p></article>';}).join('')+'</div>':'<div class="empty-state">هنوز پیشنهادی ثبت نکرده‌اید.</div>')+'</div>';
  }
  let offersPanel='';
  if (state.orderId) {
    offersPanel='<div class="panel"><div class="panel-header"><h2>پیشنهادهای سفارش #'+state.orderId+'</h2><button class="text-button" data-action="close-offers">بستن</button></div>' +
      (state.orderOffers.length?'<div class="stack">'+state.orderOffers.map(function(o){return '<article class="item-card"><h3>'+esc(o.editor_name)+'</h3><div class="item-meta"><span>'+money(o.price)+'</span><span>'+esc(o.duration_days)+' روز</span><span class="pill '+statusClass(o.status)+'">'+esc(statusName(o.status))+'</span></div><p>'+esc(o.message||'بدون توضیح')+'</p>' +
        (o.status==='pending'?'<div class="button-row"><button class="button button-success button-small" data-action="accept-offer" data-id="'+Number(o.id)+'">پذیرش پیشنهاد</button><button class="button button-danger button-small" data-action="reject-offer" data-id="'+Number(o.id)+'">رد پیشنهاد</button></div>':'')+'</article>';}).join('')+'</div>':'<div class="empty-state">پیشنهادی ثبت نشده است.</div>')+'</div>';
  }
  return '<div class="panel"><div class="panel-header"><h2>ثبت سفارش جدید</h2><span class="pill">۱ تا ۴ تخصص</span></div><form data-form="order" class="form-grid">' +
    '<div class="form-field full"><label>عنوان سفارش</label><input name="title" minlength="5" maxlength="180" required></div><div class="form-field full"><label>شرح سفارش</label><textarea name="description" minlength="20" maxlength="5000" required></textarea></div>' +
    '<div class="form-field"><label>حداقل بودجه (ریال)</label><input name="budget_min" type="number" min="0" step="0.01"></div><div class="form-field"><label>حداکثر بودجه (ریال)</label><input name="budget_max" type="number" min="0" step="0.01"></div>' +
    '<div class="form-field"><label>مدت مورد انتظار (روز)</label><input name="duration_days" type="number" min="1" max="3650"></div><div class="form-field full"><span class="field-label">تخصص‌های موردنیاز</span><div class="choice-grid">'+professionOptions()+'</div></div>' +
    '<div class="form-actions"><button class="button" type="submit">ثبت سفارش</button><span class="form-hint">حداقل یکی از مبلغ‌های بودجه باید وارد شود.</span></div></form></div>' +
    '<div class="panel"><div class="panel-header"><h2>سفارش‌های من</h2><span class="pill">'+state.data.orders.length+' سفارش</span></div>' +
    (state.data.orders.length?'<div class="stack">'+state.data.orders.map(function(o){return renderOrderCard(o,false);}).join('')+'</div>':'<div class="empty-state">هنوز سفارشی ثبت نکرده‌اید.</div>')+'</div>'+offersPanel;
}
function renderReceiptForm(p) {
  return '<form data-form="receipt" data-project-id="'+Number(p.id)+'" class="form-grid"><div class="form-field"><label>مبلغ پرداخت (ریال)</label><input name="amount" type="number" min="1" step="0.01" required></div>' +
    '<div class="form-field"><label>نوع پرداخت</label><select name="payment_type"><option value="deposit">پیش‌پرداخت</option><option value="milestone">مرحله‌ای</option><option value="final">تسویه نهایی</option><option value="other">سایر</option></select></div>' +
    '<div class="form-field full"><label>رسید تأییدشده</label>'+ownMediaOptions('payment_receipt','receipt_media_id',false)+'</div><div class="form-field full"><label>یا بارگذاری رسید جدید</label><input class="file-field" name="receipt_file" type="file" accept="image/jpeg,image/png,image/webp,application/pdf"></div>' +
    '<div class="form-actions"><button class="button button-small" type="submit">ثبت پرداخت یا بارگذاری رسید</button></div></form>'+pendingNote('payment_receipt');
}
function renderDeliveryForm(p) {
  return '<form data-form="delivery" data-project-id="'+Number(p.id)+'" class="form-grid"><div class="form-field full"><label>فایل خروجی تأییدشده</label>'+ownMediaOptions('delivery','delivery_media_id',false)+'</div>' +
    '<div class="form-field full"><label>یا بارگذاری فایل خروجی جدید</label><input class="file-field" name="delivery_file" type="file"></div><div class="form-field full"><label>توضیحات تحویل</label><textarea name="note" maxlength="2000"></textarea></div>' +
    '<div class="form-actions"><button class="button button-small" type="submit">ثبت تحویل یا بارگذاری فایل</button></div></form>'+pendingNote('delivery');
}
function renderProjects() {
  if (!state.data.projects.length) return '<div class="panel"><div class="empty-state">هنوز پروژه‌ای برای حساب شما ثبت نشده است.</div></div>';
  return '<div class="stack">'+state.data.projects.map(function(p){
    let actions='';
    if (state.user.role==='editor' && p.status==='assigned') actions+='<div class="button-row"><button class="button button-small" data-action="start-project" data-id="'+Number(p.id)+'">شروع پروژه</button></div>';
    if (state.user.role==='editor' && p.status==='in_progress') actions+='<div class="divider"></div>'+renderDeliveryForm(p);
    if (state.user.role==='employer' && ['in_progress','delivered'].includes(p.status)) actions+='<div class="divider"></div><div class="notice">مبلغ توافق‌شده: '+money(p.agreed_price)+' · پرداخت تأییدشده: '+money(p.approved_paid_total||0)+'</div>'+renderReceiptForm(p);
    if (state.user.role==='employer' && p.status==='delivered') {
      if (p.delivery_access_status==='released' && p.delivery_media_id) {
        actions+='<div class="notice success spaced-top-sm">پرداخت کامل تأیید شده است؛ فایل نهایی آزاد شده است.</div><div class="button-row spaced-top-sm"><a class="button button-success button-small" href="/api/v1/media/download?id='+Number(p.delivery_media_id)+'">دریافت فایل نهایی</a><button class="button button-small" data-action="complete-project" data-id="'+Number(p.id)+'">تکمیل پروژه</button></div>';
      } else actions+='<div class="notice warning spaced-top-sm">فایل تحویل تا تأیید مجموع پرداخت‌ها به مبلغ توافق‌شده قابل دریافت نیست.</div>';
    }
    if (['assigned','in_progress','delivered'].includes(p.status)) actions+='<div class="button-row spaced-top-sm"><button class="button button-danger button-small" data-action="dispute-project" data-id="'+Number(p.id)+'">ثبت درخواست بررسی اختلاف</button></div>';
    return '<article class="item-card"><div class="panel-header"><h3>'+esc(p.order_title)+'</h3><span class="pill '+statusClass(p.status)+'">'+esc(statusName(p.status))+'</span></div>' +
      '<div class="item-meta"><span>کد پروژه: '+esc(p.public_code)+'</span><span>قیمت: '+money(p.agreed_price)+'</span><span>زمان: '+esc(p.agreed_duration_days)+' روز</span><span>'+esc(dateText(p.created_at))+'</span></div>'+actions+'</article>';
  }).join('')+'</div>';
}
function renderChat() {
  const conversations=state.data.conversations;
  const selected=conversations.find(function(c){return Number(c.id)===Number(state.conversationId);});
  const list=conversations.length?conversations.map(function(c){
    return '<button class="conversation-button '+(Number(c.id)===Number(state.conversationId)?'active':'')+'" data-action="select-conversation" data-id="'+Number(c.id)+'" type="button"><strong>'+esc(c.other_party_name||'گفت‌وگوی پروژه')+'</strong><small>'+esc(c.last_message||'هنوز پیامی ثبت نشده است')+'</small><small>پروژه #'+esc(c.project_id||'—')+'</small></button>';
  }).join(''):'<div class="empty-state">گفت‌وگویی ندارید؛ پس از پذیرش پیشنهاد ساخته می‌شود.</div>';
  const messages=state.messages.length?state.messages.map(function(m){
    const mine=Number(m.sender_id)===Number(state.user.id);
    const files=(m.attachments||[]).map(function(a){return '<a href="/api/v1/media/download?id='+Number(a.id)+'">'+esc(a.original_name)+'</a>';}).join('');
    return '<article class="message '+(mine?'mine':'')+'"><p>'+esc(m.body||(files?'فایل پیوست‌شده':''))+'</p>'+(files?'<div class="message-attachments">'+files+'</div>':'')+'<small>'+esc(m.sender_name)+' · '+esc(dateText(m.created_at))+'</small></article>';
  }).join(''):'<div class="empty-state">پیامی در این گفت‌وگو وجود ندارد.</div>';
  return '<div class="panel"><div class="chat-layout"><aside class="chat-list">'+list+'</aside><section class="chat-window"><div class="chat-window-header">'+esc(selected?(selected.other_party_name||'گفت‌وگوی پروژه'):'یک گفت‌وگو را انتخاب کنید')+
    (selected?' · پروژه #'+esc(selected.project_id||'—'):'')+'</div><div class="message-list" id="messageList">'+messages+'</div>'+
    (selected?'<div class="chat-compose"><form data-form="chat" class="form-grid"><div class="form-field full"><label>پیام شما</label><textarea name="body" maxlength="4000"></textarea></div>' +
      '<div class="form-field full"><label>فایل‌های تأییدشده (انتخاب چندگانه)</label>'+ownMediaOptions('chat','media_file_ids',true)+'</div><div class="form-field full"><label>یا بارگذاری فایل جدید (حداکثر ۵ فایل)</label><input class="file-field" name="chat_uploads" type="file" multiple></div>' +
      '<div class="form-actions"><button class="button button-small" type="submit">ارسال پیام / بارگذاری فایل</button><button class="button button-quiet button-small" data-action="refresh-messages" type="button">تازه‌سازی پیام‌ها</button></div></form>' +
      '<p class="form-hint">فایل‌های تازه ابتدا در انتظار بررسی مدیر می‌مانند. پس از تأیید، آن‌ها را از فهرست انتخاب کنید.</p>'+pendingNote('chat')+'</div>':'')+'</section></div></div>';
}
function renderNotifications() {
  const items=state.data.notifications;
  return '<div class="panel"><div class="panel-header"><h2>صندوق اعلان‌ها</h2><div class="button-row"><span class="pill">'+state.data.unread+' خوانده‌نشده</span><button class="button button-quiet button-small" data-action="read-all">خواندن همه</button></div></div>' +
    (items.length?'<div class="stack">'+items.map(function(n){
      return '<article class="item-card"><div class="panel-header"><h3>'+esc(n.title)+'</h3><span class="pill '+(n.read_at?'':'warning')+'">'+(n.read_at?'خوانده‌شده':'جدید')+'</span></div><p>'+esc(n.body)+'</p><div class="item-meta">'+esc(dateText(n.created_at))+'</div>' +
        (!n.read_at?'<button class="text-button" data-action="mark-notification" data-id="'+Number(n.id)+'">علامت‌گذاری به‌عنوان خوانده‌شده</button>':'')+'</article>';
    }).join('')+'</div>':'<div class="empty-state">اعلانی برای نمایش وجود ندارد.</div>')+'</div>';
}
function renderProfile() {
  const p=state.profile && state.profile.profile?state.profile.profile:{};
  const u=state.user;
  let roleFields='';
  if (u.role==='editor') roleFields='<div class="form-field full"><label>معرفی کوتاه</label><textarea name="bio" maxlength="3000">'+esc(p.bio||'')+'</textarea></div><div class="form-field"><label>شهر</label><input name="city" maxlength="100" value="'+esc(p.city||'')+'"></div><div class="form-field"><label>وضعیت همکاری</label><select name="is_available"><option value="1"'+(Number(p.is_available)===1?' selected':'')+'>آماده دریافت سفارش</option><option value="0"'+(Number(p.is_available)===0?' selected':'')+'>فعلاً در دسترس نیستم</option></select></div>';
  if (u.role==='employer') roleFields='<div class="form-field"><label>نام مجموعه</label><input name="organization_name" maxlength="160" value="'+esc(p.organization_name||'')+'"></div><div class="form-field"><label>شهر</label><input name="city" maxlength="100" value="'+esc(p.city||'')+'"></div><div class="form-field"><label>روش ارتباطی</label><select name="contact_channel">'+['phone','rubika','eitaa','telegram','email','other'].map(function(v){return '<option value="'+v+'"'+(p.contact_channel===v?' selected':'')+'>'+v+'</option>';}).join('')+'</select></div><div class="form-field"><label>شناسه تماس</label><input name="contact_value" maxlength="190" value="'+esc(p.contact_value||'')+'"></div><div class="form-field full"><label>وب‌سایت</label><input name="website_url" type="url" maxlength="255" value="'+esc(p.website_url||'')+'"></div>';
  const rows=[['نام نمایشی',u.display_name],['نام کاربری',u.username],['نقش',roles[u.role]],['ایمیل',u.email||'ثبت نشده'],['تلفن',u.phone||'ثبت نشده'],['وضعیت',statusName(u.status)]];
  const professions=(p.professions||[]).map(function(x){return '<span class="pill">'+esc(x.title_fa)+'</span>';}).join(' ');
  return '<div class="panel"><div class="panel-header"><h2>ویرایش پروفایل</h2></div><form data-form="profile" class="form-grid"><div class="form-field"><label>نام نمایشی</label><input name="display_name" maxlength="100" required value="'+esc(u.display_name)+'"></div><div class="form-field"><label>شماره تماس</label><input name="phone" maxlength="32" value="'+esc(u.phone||'')+'"></div>'+roleFields+
    '<div class="form-actions"><button class="button" type="submit">ذخیره تغییرات</button><span class="form-hint">تغییر ایمیل تا فعال‌شدن تأیید ایمیل غیرفعال است.</span></div></form><div class="divider"></div><h3 class="section-title">اطلاعات فعلی</h3><div class="profile-list">'+
    rows.map(function(r){return '<div class="profile-value"><small>'+esc(r[0])+'</small><strong>'+esc(r[1])+'</strong></div>';}).join('')+'</div>'+
    (u.role==='editor'?'<div class="divider"></div><h3 class="section-title">تخصص‌ها</h3><div class="button-row">'+(professions||'تخصصی ثبت نشده است.')+'</div>':'')+'</div>';
}
function renderAdmin() {
  const m=state.data.analytics&&state.data.analytics.metrics?state.data.analytics.metrics:{};
  const apps=state.data.applications,payments=state.data.payments,files=state.data.pendingMedia;
  const appCards=apps.length?apps.map(function(a){
    return '<article class="item-card"><h3>'+esc(a.full_name)+'</h3><div class="item-meta"><span>@'+esc(a.username)+'</span><span>'+esc(a.city)+'</span><span>'+esc(a.contact_channel)+': '+esc(a.contact_value)+'</span></div><p>'+esc(a.description||'بدون توضیح')+'</p><div class="button-row"><button class="button button-success button-small" data-action="review-application" data-id="'+Number(a.id)+'" data-decision="approved">تأیید درخواست</button><button class="button button-danger button-small" data-action="review-application" data-id="'+Number(a.id)+'" data-decision="rejected">رد درخواست</button></div></article>';
  }).join(''):'<div class="empty-state">درخواست کارفرمایی در انتظار بررسی وجود ندارد.</div>';
  const paymentCards=payments.length?payments.map(function(p){
    return '<article class="item-card"><h3>'+esc(p.order_title)+'</h3><div class="item-meta"><span>کارفرما: '+esc(p.payer_name)+'</span><span>'+money(p.amount)+'</span><span>پروژه: '+esc(p.project_code)+'</span></div><div class="button-row"><a class="button button-quiet button-small" href="/api/v1/media/download?id='+Number(p.receipt_media_id)+'">دریافت رسید</a><button class="button button-success button-small" data-action="review-payment" data-id="'+Number(p.id)+'" data-decision="approved">تأیید پرداخت</button><button class="button button-danger button-small" data-action="review-payment" data-id="'+Number(p.id)+'" data-decision="rejected">رد پرداخت</button></div></article>';
  }).join(''):'<div class="empty-state">رسید پرداخت در انتظار بررسی وجود ندارد.</div>';
  const mediaCards=files.length?files.map(function(f){
    return '<article class="item-card"><h3>'+esc(f.original_name)+'</h3><div class="item-meta"><span>مالک: '+esc(f.display_name)+'</span><span>'+esc(f.mime_type)+'</span><span>'+esc(f.size_bytes)+' بایت</span><span>#'+Number(f.id)+'</span></div><div class="button-row"><a class="button button-quiet button-small" href="/api/v1/media/download?id='+Number(f.id)+'">دریافت برای بررسی</a><button class="button button-success button-small" data-action="review-media" data-id="'+Number(f.id)+'" data-result="clean">تأیید فایل</button><button class="button button-danger button-small" data-action="review-media" data-id="'+Number(f.id)+'" data-result="blocked">مسدودکردن</button></div></article>';
  }).join(''):'<div class="empty-state">فایل قرنطینه‌شده‌ای برای بررسی وجود ندارد.</div>';
  return '<div class="card-grid">'+metric('سفارش‌های ثبت‌شده',m.orders_created||0,'۳۰ روز اخیر')+metric('پیشنهادهای ارسالی',m.offers_submitted||0,'۳۰ روز اخیر')+metric('پروژه‌های تکمیل‌شده',m.projects_completed||0,'۳۰ روز اخیر')+metric('نرخ تبدیل سفارش',(m.order_to_project_ratio_percent||0)+'٪','سفارش به پروژه')+'</div>'+
    '<div class="panel"><div class="panel-header"><h2>درخواست‌های کارفرمایی</h2><span class="pill">'+apps.length+' مورد</span></div><div class="stack">'+appCards+'</div></div>'+
    '<div class="panel"><div class="panel-header"><h2>رسیدهای پرداخت</h2><span class="pill">'+payments.length+' مورد</span></div><div class="stack">'+paymentCards+'</div></div>'+
    '<div class="panel"><div class="panel-header"><h2>بررسی فایل‌های بارگذاری‌شده</h2><span class="pill">'+files.length+' مورد</span></div><div class="notice warning">بررسی فایل فعلاً دستی است و جایگزین آنتی‌ویروس یا اسکن خودکار بدافزار نیست.</div><div class="stack spaced-top">'+mediaCards+'</div></div>';
}

async function loadData() {
  const jobs=[['profile','/me/profile'],['notifications','/notifications'],['projects','/projects/mine'],['conversations','/conversations'],['ownMedia','/media/mine']];
  if (state.user.role==='editor') jobs.push(['openOrders','/orders/open'],['offers','/offers/mine']);
  else if (state.user.role==='employer') jobs.push(['orders','/orders/mine']);
  else jobs.push(['applications','/admin/employer-applications?status=pending'],['payments','/admin/payments/pending'],['pendingMedia','/admin/media/pending'],['analytics','/admin/analytics/overview']);
  const results=await Promise.allSettled(jobs.map(function(j){return api(j[1]);}));
  results.forEach(function(r,i){
    if (r.status==='rejected') {
      if (r.reason&&r.reason.status===401) throw r.reason;
      console.warn('Dashboard request failed:',jobs[i][0],r.reason&&r.reason.message);
      return;
    }
    const key=jobs[i][0],v=r.value;
    if (key==='profile') {state.profile=v;state.user=v.user;}
    else if (key==='notifications') {state.data.notifications=v.items||[];state.data.unread=Number(v.unread_count||0);}
    else if (key==='projects') state.data.projects=v.projects||[];
    else if (key==='conversations') state.data.conversations=v.conversations||[];
    else if (key==='ownMedia') state.data.ownMedia=v.media||[];
    else if (key==='openOrders') state.data.openOrders=v.orders||[];
    else if (key==='offers') state.data.offers=v.offers||[];
    else if (key==='orders') state.data.orders=v.orders||[];
    else if (key==='applications') state.data.applications=v.applications||[];
    else if (key==='payments') state.data.payments=v.payments||[];
    else if (key==='pendingMedia') state.data.pendingMedia=v.media||[];
    else if (key==='analytics') state.data.analytics=v;
  });
  if (state.conversationId && !state.data.conversations.some(function(c){return Number(c.id)===Number(state.conversationId);})) {
    state.conversationId=null;state.messages=[];
  }
}
async function navigate(view) {
  if (view==='admin' && state.user.role!=='admin') return;
  state.view=view;await loadData();render();
}
async function loadConversation(id) {
  state.conversationId=Number(id);
  const result=await api('/messages?conversation_id='+encodeURIComponent(id)+'&limit=60');
  state.messages=result.messages||[];
  await api('/messages/read',{method:'POST',body:{conversation_id:Number(id)}});
  await loadData();render();
}

async function action(button) {
  const name=button.dataset.action,id=Number(button.dataset.id||0);
  if (name==='auth-tab') {state.authTab=button.dataset.tab;renderAuth();return;}
  if (name==='navigate') {await navigate(button.dataset.view);return;}
  if (name==='refresh') {await loadData();render();notify('اطلاعات تازه شد.','success');return;}
  if (name==='retry-boot') {await boot();return;}
  if (name==='close-offers') {state.orderId=null;state.orderOffers=[];render();return;}
  if (name==='load-offers') {
    const result=await api('/offers?order_id='+id);
    state.orderId=id;state.orderOffers=result.offers||[];render();return;
  }
  if (name==='accept-offer'||name==='reject-offer') {
    await api(name==='accept-offer'?'/offers/accept':'/offers/reject',{method:'POST',body:{offer_id:id}});
    state.orderId=null;await loadData();render();
    notify(name==='accept-offer'?'پیشنهاد پذیرفته شد و پروژه ساخته شد.':'پیشنهاد رد شد.','success');return;
  }
  if (name==='cancel-order') {
    if (!confirm('این سفارش لغو شود؟ پیشنهادهای در انتظار نیز رد خواهند شد.')) return;
    await api('/orders/cancel',{method:'POST',body:{order_id:id}});
    await loadData();render();notify('سفارش لغو شد.','success');return;
  }
  if (name==='start-project') {
    await api('/projects/start',{method:'POST',body:{project_id:id}});
    await loadData();render();notify('پروژه شروع شد.','success');return;
  }
  if (name==='complete-project') {
    if (!confirm('پروژه تکمیل‌شده ثبت شود؟')) return;
    await api('/projects/complete',{method:'POST',body:{project_id:id}});
    await loadData();render();notify('پروژه تکمیل شد.','success');return;
  }
  if (name==='dispute-project') {
    const reason=prompt('توضیح کوتاه درباره اختلاف (اختیاری):');
    if (reason===null) return;
    await api('/projects/dispute',{method:'POST',body:{project_id:id,reason:reason}});
    await loadData();render();notify('درخواست بررسی اختلاف ثبت شد.','success');return;
  }
  if (name==='select-conversation') {await loadConversation(id);return;}
  if (name==='refresh-messages') {if(state.conversationId) await loadConversation(state.conversationId);return;}
  if (name==='mark-notification') {
    await api('/notifications/read',{method:'POST',body:{notification_id:id}});
    await loadData();render();return;
  }
  if (name==='read-all') {
    await api('/notifications/read-all',{method:'POST',body:{}});
    await loadData();render();notify('همه اعلان‌ها خوانده شدند.','success');return;
  }
  if (name==='review-application') {
    const note=prompt('توضیح بررسی (اختیاری):')||'';
    await api('/admin/employer-applications/review',{method:'POST',body:{application_id:id,decision:button.dataset.decision,note:note}});
    await loadData();render();notify('درخواست کارفرمایی بررسی شد.','success');return;
  }
  if (name==='review-payment') {
    const note=prompt('توضیح بررسی رسید (اختیاری):')||'';
    await api('/admin/payments/review',{method:'POST',body:{payment_id:id,decision:button.dataset.decision,note:note}});
    await loadData();render();notify('رسید پرداخت بررسی شد.','success');return;
  }
  if (name==='review-media') {
    const note=prompt('توضیح بررسی فایل (اختیاری):')||'';
    await api('/admin/media/review',{method:'POST',body:{media_id:id,result:button.dataset.result,note:note}});
    await loadData();render();notify(button.dataset.result==='clean'?'فایل تأیید شد.':'فایل مسدود شد.','success');
  }
}

async function submitForm(form) {
  const type=form.dataset.form,values=new FormData(form);
  if (type==='login') {
    const result=await api('/auth/login',{method:'POST',body:{identifier:values.get('identifier'),password:values.get('password')}});
    state.user=result.user;
    const session=await refreshSession();
    if (!session.authenticated) throw new Error('ورود انجام شد اما نشست قابل بازیابی نیست.');
    await loadData();state.view='overview';render();notify('با موفقیت وارد شدید.','success');return;
  }
  if (type==='register') {
    const role=values.get('role');
    const body={username:values.get('username'),display_name:values.get('display_name'),email:values.get('email')||null,
      phone:values.get('phone')||null,password:values.get('password'),password_confirmation:values.get('password_confirmation'),role:role};
    if (role==='editor') {
      body.city=values.get('city')||null;body.professions=selectedProfessions(form);
      if (body.professions.length<1||body.professions.length>4) throw new Error('برای ثبت‌نام ادیتور باید یک تا چهار تخصص انتخاب کنید.');
    } else {
      body.full_name=values.get('full_name');body.city=values.get('employer_city');
      body.contact_channel=values.get('contact_channel');body.contact_value=values.get('contact_value');
      body.description=values.get('description')||null;
    }
    const result=await api('/auth/register',{method:'POST',body:body});
    state.authTab='login';renderAuth();notify(result.message||'ثبت‌نام انجام شد؛ درخواست کارفرمایی پس از تأیید فعال می‌شود.','success');return;
  }
  if (type==='order') {
    const ids=selectedProfessions(form);
    if (ids.length<1||ids.length>4) throw new Error('برای سفارش باید یک تا چهار تخصص انتخاب کنید.');
    if (!values.get('budget_min')&&!values.get('budget_max')) throw new Error('حداقل یا حداکثر بودجه را وارد کنید.');
    await api('/orders',{method:'POST',body:{title:values.get('title'),description:values.get('description'),
      budget_min:values.get('budget_min')||null,budget_max:values.get('budget_max')||null,
      duration_days:values.get('duration_days')||null,profession_ids:ids}});
    await loadData();render();notify('سفارش ثبت شد.','success');return;
  }
  if (type==='offer') {
    await api('/offers',{method:'POST',body:{order_id:Number(form.dataset.orderId),price:values.get('price'),
      duration_days:values.get('duration_days'),message:values.get('message')||null}});
    await loadData();render();notify('پیشنهاد شما ثبت شد.','success');return;
  }
  if (type==='chat') {
    const conversationId=Number(state.conversationId);
    if (!conversationId) throw new Error('ابتدا یک گفت‌وگو را انتخاب کنید.');
    const body=String(values.get('body')||'').trim();
    const select=form.querySelector('select[name="media_file_ids"]');
    const mediaIds=select?Array.from(select.selectedOptions).map(function(o){return Number(o.value);}):[];
    const uploads=form.querySelector('input[name="chat_uploads"]').files;
    if (uploads.length>5) throw new Error('حداکثر پنج فایل در هر نوبت مجاز است.');
    if (!body&&!mediaIds.length&&!uploads.length) throw new Error('متن پیام یا فایل پیوست را وارد کنید.');
    for (const file of uploads) await uploadPrivate(file,'chat');
    if (body||mediaIds.length) await api('/messages',{method:'POST',body:{conversation_id:conversationId,body:body,media_file_ids:mediaIds}});
    await loadData();
    if (state.conversationId) {
      const result=await api('/messages?conversation_id='+conversationId+'&limit=60');
      state.messages=result.messages||[];
    }
    render();notify(uploads.length?'فایل بارگذاری شد و تا بررسی مدیر در انتظار می‌ماند.':'پیام ارسال شد.','success');return;
  }
  if (type==='receipt') {
    const file=form.querySelector('input[name="receipt_file"]').files[0];
    if (file) {
      await uploadPrivate(file,'payment_receipt');await loadData();render();
      notify('رسید بارگذاری شد؛ پس از تأیید مدیر، آن را از فهرست انتخاب کنید.','success');return;
    }
    const mediaId=Number(values.get('receipt_media_id')||0);
    if (!mediaId) throw new Error('یک رسید تأییدشده انتخاب یا فایل جدید بارگذاری کنید.');
    await api('/payments/receipt',{method:'POST',body:{project_id:Number(form.dataset.projectId),receipt_media_id:mediaId,
      amount:values.get('amount'),payment_type:values.get('payment_type')}});
    await loadData();render();notify('رسید برای بررسی مالی ارسال شد.','success');return;
  }
  if (type==='delivery') {
    const file=form.querySelector('input[name="delivery_file"]').files[0];
    if (file) {
      await uploadPrivate(file,'delivery');await loadData();render();
      notify('فایل تحویل بارگذاری شد؛ پس از تأیید مدیر آن را از فهرست انتخاب و ثبت کنید.','success');return;
    }
    const mediaId=Number(values.get('delivery_media_id')||0);
    if (!mediaId) throw new Error('یک فایل تأییدشده انتخاب یا فایل جدید بارگذاری کنید.');
    await api('/projects/deliver',{method:'POST',body:{project_id:Number(form.dataset.projectId),media_file_id:mediaId,note:values.get('note')||null}});
    await loadData();render();notify('تحویل ثبت شد؛ فایل تا تسویه کامل قفل می‌ماند.','success');return;
  }
  if (type==='profile') {
    const body={display_name:values.get('display_name'),email:state.user.email||null,phone:values.get('phone')||null};
    if (state.user.role==='editor') {
      body.bio=values.get('bio')||null;body.city=values.get('city')||null;body.is_available=values.get('is_available')==='1';
    } else if (state.user.role==='employer') {
      body.organization_name=values.get('organization_name')||null;body.city=values.get('city')||null;
      body.contact_channel=values.get('contact_channel');body.contact_value=values.get('contact_value')||null;
      body.website_url=values.get('website_url')||null;
    }
    state.profile=await api('/me/profile',{method:'POST',body:body});state.user=state.profile.user;render();notify('پروفایل ذخیره شد.','success');
  }
}

root.addEventListener('click',async function(event){
  const button=event.target.closest('[data-action]');
  if (!button) return;
  try { await action(button); } catch(error) { notify(error.message||'عملیات انجام نشد.','error'); }
});
root.addEventListener('submit',async function(event){
  const form=event.target.closest('form[data-form]');
  if (!form) return;
  event.preventDefault();
  const button=form.querySelector('button[type="submit"]');
  if (button) button.disabled=true;
  try { await submitForm(form); } catch(error) { notify(error.message||'فرم ارسال نشد.','error'); }
  finally { if(button&&button.isConnected) button.disabled=false; }
});
root.addEventListener('change',function(event){
  if (event.target.name==='role') {
    const employer=event.target.value==='employer';
    const employerFields=root.querySelector('#employerRegisterFields');
    const editorFields=root.querySelector('#editorRegisterFields');
    if (employerFields) employerFields.hidden=!employer;
    if (editorFields) editorFields.hidden=employer;
  }
  if (event.target.name==='profession_ids[]') {
    const checked=root.querySelectorAll('input[name="profession_ids[]"]:checked');
    if (checked.length>4) {event.target.checked=false;notify('حداکثر چهار تخصص می‌توانید انتخاب کنید.','error');}
  }
});
logoutButton.addEventListener('click',async function(){
  logoutButton.disabled=true;
  try {
    await api('/session/logout',{method:'POST',body:{}});
    state.user=null;state.profile=null;state.conversationId=null;state.messages=[];
    state.data={orders:[],openOrders:[],offers:[],projects:[],conversations:[],notifications:[],unread:0,
      applications:[],payments:[],pendingMedia:[],ownMedia:[],analytics:null};
    await refreshSession();state.authTab='login';renderAuth();notify('از حساب خارج شدید.','success');
  } catch(error) {notify(error.message||'خروج انجام نشد.','error');}
  finally {logoutButton.disabled=false;}
});

async function loadData() {
  const jobs=[['profile','/me/profile'],['notifications','/notifications'],['projects','/projects/mine'],
    ['conversations','/conversations'],['ownMedia','/media/mine']];
  if (state.user.role==='editor') jobs.push(['openOrders','/orders/open'],['offers','/offers/mine']);
  else if (state.user.role==='employer') jobs.push(['orders','/orders/mine']);
  else jobs.push(['applications','/admin/employer-applications?status=pending'],['payments','/admin/payments/pending'],
    ['pendingMedia','/admin/media/pending'],['analytics','/admin/analytics/overview']);
  const results=await Promise.allSettled(jobs.map(function(job){return api(job[1]);}));
  results.forEach(function(result,index){
    if (result.status==='rejected') {
      if (result.reason&&result.reason.status===401) throw result.reason;
      console.warn('Dashboard request failed:',jobs[index][0],result.reason&&result.reason.message);return;
    }
    const key=jobs[index][0],value=result.value;
    if (key==='profile') {state.profile=value;state.user=value.user;}
    else if (key==='notifications') {state.data.notifications=value.items||[];state.data.unread=Number(value.unread_count||0);}
    else if (key==='projects') state.data.projects=value.projects||[];
    else if (key==='conversations') state.data.conversations=value.conversations||[];
    else if (key==='ownMedia') state.data.ownMedia=value.media||[];
    else if (key==='openOrders') state.data.openOrders=value.orders||[];
    else if (key==='offers') state.data.offers=value.offers||[];
    else if (key==='orders') state.data.orders=value.orders||[];
    else if (key==='applications') state.data.applications=value.applications||[];
    else if (key==='payments') state.data.payments=value.payments||[];
    else if (key==='pendingMedia') state.data.pendingMedia=value.media||[];
    else if (key==='analytics') state.data.analytics=value;
  });
  if (state.conversationId&&!state.data.conversations.some(function(c){return Number(c.id)===Number(state.conversationId);})) {
    state.conversationId=null;state.messages=[];
  }
}
async function boot() {
  loading('در حال آماده‌سازی انجمن…');
  try {
    const results=await Promise.all([refreshSession(),api('/professions')]);
    state.professions=results[1].professions||[];
    apiState.textContent='اتصال به سامانه برقرار است';
    if (results[0].authenticated) {
      state.profile=await api('/me/profile');state.user=state.profile.user;
      await loadData();render();
    } else {state.user=null;renderAuth();}
  } catch(error) {
    apiState.textContent='اتصال به سامانه برقرار نشد';
    root.innerHTML='<div class="panel"><div class="empty-state"><strong>اتصال به سامانه برقرار نشد.</strong><p>'+esc(error.message)+
      '</p><button class="button" data-action="retry-boot" type="button">تلاش دوباره</button></div></div>';
  }
}
boot();