/* ============================================================
   SRAMS — front-end application script
   dashboard.php calls initApp(SESSION.role).
   Every list is fetched from /api/; nothing is hard-coded.
   ============================================================ */

/* ------------------ API ------------------ */
const API = {
  async get(path, params = {}) {
    const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v != null));
    const qs = new URLSearchParams(clean).toString();
    return handle(await fetch(`api/${path}${qs ? '?' + qs : ''}`, { credentials: 'same-origin' }));
  },
  async post(path, body) {
    return handle(await fetch(`api/${path}`, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    }));
  },
  async form(path, formData) {
    return handle(await fetch(`api/${path}`, {
      method: 'POST', credentials: 'same-origin', body: formData,
    }));
  },
};
async function handle(res) {
  if (res.status === 401) { location.href = 'index.php'; return { ok: false }; }
  try { return await res.json(); }
  catch { return { ok: false, msg: 'Server error — check the PHP error log' }; }
}

/* ------------------ ROLE CONFIG ------------------
   The keys match user_role in the database and the value returned by
   effectiveRole() in includes/auth.php.                              */
const ROLES = {
  librarian: {
    label: 'Librarian (Admin)', home: 'stats',
    nav: [{ sec: 'Repository' },
      { page: 'stats',    label: 'Analytics dashboard', icon: '\u25A6' },
      { page: 'search',   label: 'Browse archive',      icon: '\u2315' },
      { page: 'outputs',  label: 'Manage outputs',      icon: '\u25A4' },
      { page: 'agenda',   label: 'Research agenda',     icon: '\u2691' },
      { sec: 'Administration' },
      { page: 'accounts', label: 'Roles & accounts',    icon: '\u25C9' },
      { page: 'logs',     label: 'Activity logs',       icon: '\u2261' },
      { page: 'settings', label: 'Account settings',    icon: '\u2699' }],
  },
  program_head: {
    label: 'Program Head', home: 'stats',
    nav: [{ sec: 'Repository' },
      { page: 'stats',    label: 'Analytics dashboard', icon: '\u25A6' },
      { page: 'search',   label: 'Browse archive',      icon: '\u2315' },
      { page: 'outputs',  label: 'Manage outputs',      icon: '\u25A4' },
      { page: 'agenda',   label: 'Research agenda',     icon: '\u2691' },
      { sec: 'Administration' },
      { page: 'accounts', label: 'Faculty & advisers',  icon: '\u25C9' },
      { page: 'logs',     label: 'Activity logs',       icon: '\u2261' },
      { page: 'settings', label: 'Account settings',    icon: '\u2699' }],
  },
  class_adviser: {
    label: 'Class Adviser', home: 'stats',
    nav: [{ sec: 'Repository' },
      { page: 'stats',    label: 'Analytic reports',    icon: '\u25A6' },
      { page: 'search',   label: 'Browse archive',      icon: '\u2315' },
      { page: 'upload',   label: 'Upload output',       icon: '\u21E7' },
      { page: 'outputs',  label: 'Manage outputs',      icon: '\u25A4' },
      { page: 'requests', label: 'View requests',       icon: '\u2709', badge: true },
      { sec: 'My class' },
      { page: 'accounts', label: 'Students & advisers', icon: '\u25C9' },
      { page: 'settings', label: 'Account settings',    icon: '\u2699' }],
  },
  technical_adviser: {
    label: 'Technical Adviser', home: 'stats',
    nav: [{ sec: 'Repository' },
      { page: 'stats',    label: 'Analytic reports', icon: '\u25A6' },
      { page: 'search',   label: 'Browse archive',   icon: '\u2315' },
      { page: 'upload',   label: 'Upload output',    icon: '\u21E7' },
      { page: 'outputs',  label: 'Manage outputs',   icon: '\u25A4' },
      { page: 'requests', label: 'View requests',    icon: '\u2709', badge: true },
      { page: 'settings', label: 'Account settings', icon: '\u2699' }],
  },
  student: {
    label: 'Student', home: 'search',
    nav: [{ sec: 'Archive' },
      { page: 'search',   label: 'Search archive',   icon: '\u2315' },
      { page: 'settings', label: 'Account settings', icon: '\u2699' }],
  },
  crp: {
    label: 'Center for Research and Publications', home: 'stats',
    nav: [{ sec: 'Monitoring' },
      { page: 'stats',    label: 'Analytics dashboard', icon: '\u25A6' },
      { page: 'agenda',   label: 'Research agenda',     icon: '\u2691' },
      { page: 'settings', label: 'Account settings',    icon: '\u2699' }],
  },
};
ROLES.faculty = { ...ROLES.student, label: 'Faculty' };

/* ------------------ PAGE MARKUP ------------------ */
const SECTIONS = {

stats: `<section class="page" id="page-stats">
  <div class="page-head">
    <div><h2>Analytics dashboard</h2><p>Repository activity across the archive</p></div>
    <button class="btn btn-primary btn-sm" onclick="updateReportScopeFields();openModal('reportModal')">Generate report</button>
  </div>
  <div class="card analytics-filter-card">
    <div class="analytics-filter-head"><h3>Filter analytics</h3>
      <button class="btn btn-ghost btn-sm" onclick="clearDashboardFilters()">Clear filters</button></div>
    <div class="grid-4">
      <div class="field"><label for="dashCollege">College</label><select id="dashCollege" onchange="dashboardCollegeChanged()"><option value="">All colleges</option></select></div>
      <div class="field"><label for="dashProgram">Program</label><select id="dashProgram" onchange="applyDashboardFilters()"><option value="">All programs</option></select></div>
      <div class="field"><label for="dashYearFrom">Year completed from</label><input type="number" id="dashYearFrom" min="1900" max="2200" onchange="applyDashboardFilters()" placeholder="Any year"></div>
      <div class="field"><label for="dashYearTo">Year completed to</label><input type="number" id="dashYearTo" min="1900" max="2200" onchange="applyDashboardFilters()" placeholder="Any year"></div>
      <div class="field"><label for="dashAccess">Access level</label><select id="dashAccess" onchange="applyDashboardFilters()">
        <option value="">All access levels</option><option value="public">Public</option><option value="restricted">Restricted</option>
      </select></div>
      <div class="field"><label for="dashWorkStatus">Research status</label><select id="dashWorkStatus" onchange="applyDashboardFilters()">
        <option value="active">Active</option><option value="archived">Archived</option><option value="all">All statuses</option>
      </select></div>
      <div class="field"><label for="dashRequestFrom">Requests from</label><input type="date" id="dashRequestFrom" onchange="applyDashboardFilters()"></div>
      <div class="field"><label for="dashRequestTo">Requests to</label><input type="date" id="dashRequestTo" onchange="applyDashboardFilters()"></div>
    </div>
    <p class="hint analytics-filter-hint">Research output, request history, agenda, and program metrics update with these filters. Search activity remains across the archive.</p>
  </div>
  <div class="grid-4">
    <div class="stat"><div class="num" id="sTotal">&mdash;</div><div class="lbl">Research outputs</div><div class="delta" id="sTotalD"></div></div>
    <div class="stat"><div class="num" id="sSearch">&mdash;</div><div class="lbl">Searches this week</div><div class="delta" id="sSearchD"></div></div>
    <div class="stat"><div class="num" id="sPending">&mdash;</div><div class="lbl">Pending view requests</div><div class="delta warn" id="sPendingD"></div></div>
    <div class="stat"><div class="num" id="sSem">&mdash;</div><div class="lbl">Uploads this semester</div><div class="delta"></div></div>
  </div>
  <div class="grid-2" style="margin-top:16px">
    <div class="card"><h3>Outputs by college &amp; program</h3><div class="program-groups" id="barsBox"></div></div>
    <div class="card">
      <div class="field" id="agendaArchiveFilterWrap" style="display:none;max-width:300px;margin-bottom:16px">
        <label for="agendaArchiveFilter">Filter agendas</label>
        <select id="agendaArchiveFilter" onchange="renderAgenda()">
          <option value="all">All agendas</option>
          <option value="eligible">Eligible to archive (older than 10 years)</option>
          <option value="archived">Archived agendas</option>
        </select>
      </div><h3>Search activity &mdash; last 8 weeks</h3><div id="trendBox"></div></div>
  </div>
  <div class="grid-2" style="margin-top:16px">
    <div class="card"><h3>Most viewed</h3>
      <table><thead><tr><th>Research output</th><th>Program</th><th style="text-align:right">Views</th></tr></thead>
      <tbody id="topViewedBody"></tbody></table></div>
    <div class="card"><h3>Outputs by research agenda</h3>
      <table><thead><tr><th>Agenda</th><th style="text-align:right">Tagged</th></tr></thead>
      <tbody id="byAgendaBody"></tbody></table></div>
  </div>
  <div class="card" style="margin-top:16px">
    <div class="analytics-filter-head">
      <div><h3>View request history</h3><p class="hint" style="margin:4px 0 0">See who requested each work, who it was sent to, and who made the decision.</p></div>
      <button class="btn btn-ghost btn-sm" onclick="exportRequestHistory()">Export request log</button>
    </div>
    <div style="overflow-x:auto">
      <table><thead><tr><th>Research output / purpose</th><th>Requested by</th><th>Sent to</th><th>Request</th><th>Decision</th><th>Decided by</th></tr></thead>
      <tbody id="requestHistoryBody"><tr><td colspan="6" style="color:var(--muted)">Loading request history…</td></tr></tbody></table>
    </div>
  </div>
</section>`,

search: `<section class="page" id="page-search">
  <div class="page-head"><div><h2>Search the archive</h2><p>Find published student research across all programs</p></div></div>
  <div class="ai-search">
    <h3><span class="spark">&#10022;</span> Intelligent search</h3>
    <p>Ask in plain language &mdash; the system matches meaning, not just keywords.</p>
    <div class="row">
      <input type="text" id="aiQuery" aria-label="Intelligent search query"
             placeholder="e.g. studies about helping farmers with technology"
             onkeydown="if(event.key==='Enter')runAiSearch()">
      <button class="btn btn-gold" aria-label="Run Intelligent search" onclick="runAiSearch()">Search</button>
    </div>
  </div>
  <div class="card"><h3>Traditional search</h3>
    <div class="searchbar">
      <input type="text" id="kwQuery" placeholder="Search by title, author, keyword, or scanned text&hellip;" oninput="debouncedSearch()">
      <select id="fProgram" onchange="renderResults()"><option value="">All programs</option></select>
      <select id="fYear"    onchange="renderResults()"><option value="">All years</option></select>
      <select id="fAgenda"  onchange="renderResults()"><option value="">All research agenda</option></select>
      <select id="fAuthor"  onchange="renderResults()"><option value="">All authors</option></select>
      <select id="fKeyword" onchange="renderResults()"><option value="">All keyword tags</option></select>
      <select id="fAccess"  onchange="renderResults()"><option value="">All access levels</option><option value="public">Public</option><option value="restricted">Restricted</option></select>
      <button class="btn btn-ghost" onclick="clearFilters()">Clear</button>
    </div>
  </div>
  <section class="card search-results" id="searchResults" aria-labelledby="resultsTitle">
    <header class="search-results-heading">
      <h3 id="resultsTitle" tabindex="-1">Traditional search results</h3>
      <p class="search-results-query" id="resultsQuery" hidden></p>
      <p class="results-meta" id="resultsMeta" role="status"></p>
    </header>
    <div class="search-results-list" id="results"></div>
  </section>
</section>`,

upload: `<section class="page" id="page-upload">
  <div class="page-head"><div><h2>Upload research output</h2><p>Add a softcopy or scanned manuscript to the archive</p></div></div>
  <div class="card">
    <input type="file" id="upDigitalFiles" accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document" style="display:none" multiple onchange="fileChosen('digital')">
    <input type="file" id="upScannedFiles" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" style="display:none" multiple onchange="fileChosen('scanned')">
    <div class="upload-paths">
      <div class="upload-path" ondragover="event.preventDefault()" ondrop="event.preventDefault();fileDropped(event,'digital')">
        <h3>PDF or DOCX</h3><p>Choose one or more digital manuscript files.</p>
        <button type="button" class="btn btn-ghost" onclick="chooseUploadFiles('digital')">Choose PDF/DOCX files</button>
      </div>
      <div class="upload-path" ondragover="event.preventDefault()" ondrop="event.preventDefault();fileDropped(event,'scanned')">
        <h3>Scanned pages</h3><p>Choose one or more scanned PDFs or image pages. OCR adds searchable text to each scanned PDF.</p>
        <button type="button" class="btn btn-ghost" onclick="chooseUploadFiles('scanned')">Choose scanned files</button>
      </div>
    </div>
    <p class="hint" style="margin:-4px 0 14px">You can choose files from both paths; they will be attached to the same research output.</p>
    <div class="upload-selection" id="uploadSelection" style="display:none"><span id="uploadZoneTxt"></span><button type="button" class="btn btn-ghost btn-sm" onclick="clearUploadFiles()">Clear selection</button></div>
    <div class="grid-2" style="margin-top:20px">
      <div class="field"><label>Research title</label><input type="text" id="upTitle" placeholder="Full thesis title"></div>
      <div class="field"><label>Authors</label>
        <input type="search" id="upAuthorSearch" placeholder="Search users by name, ID, or program" oninput="renderUploadAuthorOptions()" autocomplete="off">
        <div id="upAuthorOptions" class="upload-author-options" role="listbox" aria-label="Available user authors"></div>
        <div id="upSelectedAuthors" class="upload-author-selected"></div>
        <div class="hint">The uploader is added first by default. Remove them if they are not an author; select authors in manuscript order.</div></div>
      <div class="field"><label for="upProgram">Program</label><select id="upProgram" required></select></div>
      <div class="field"><label>Year completed</label><select id="upYear"></select></div>
      <div class="field"><label>Research agenda</label><select id="upAgenda"></select></div>
      <div class="field"><label>Access level</label><select id="upAccess">
        <option value="public">Public &mdash; abstract and full text</option>
        <option value="restricted">Restricted &mdash; abstract only, request to view</option></select></div>
    </div>
    <div class="field"><label>Abstract</label><textarea rows="4" id="upAbstract" placeholder="Paste the abstract&hellip;"></textarea></div>
    <div class="field keyword-editor"><label for="upKeywordInput">Keyword tags</label>
      <div class="keyword-entry"><input type="text" id="upKeywordInput" maxlength="50" placeholder="Enter one keyword, then press Enter or Add" onkeydown="if(event.key==='Enter'){event.preventDefault();addUploadKeyword()}">
        <button type="button" class="btn btn-ghost" onclick="addUploadKeyword()">Add tag</button></div>
      <div id="upKeywordChips" class="keyword-chips"></div>
      <div class="popular-keyword-wrap"><span class="hint">Popular tags — select to add</span><div id="upPopularKeywords" class="popular-keywords"></div></div>
      <input type="hidden" id="upKeywords"></div>
    <div id="uploadQrBox" style="display:none;margin-top:18px;padding:14px;border:1px solid var(--line);border-radius:12px;background:#faf7ef;align-items:center;gap:16px;">
      <img id="uploadQrImg" src="" alt="QR code containing the research abstract text" onclick="showQrPreview(this.src, document.getElementById('upTitle').value)" style="width:220px;height:220px;object-fit:contain;border-radius:10px;background:white;border:1px solid var(--line);display:none;cursor:zoom-in">
      <div>
        <div id="uploadQrTitle" style="font-weight:700;margin-bottom:6px">Offline text QR code</div>
        <div style="color:var(--muted);font-size:13px;line-height:1.5">Contains the research title and abstract as plain text, not a website link. Scan offline; click the code to enlarge it.</div>
        <div id="uploadQrError" style="display:none;color:var(--red);font-size:13px;margin-top:8px"></div>
      </div>
    </div>
    <button class="btn btn-primary" id="upBtn" onclick="submitUpload()">Upload to archive</button>
  </div>
</section>`,

outputs: `<section class="page" id="page-outputs">
  <div class="page-head">
    <div><h2>Manage research outputs</h2><p id="outputsSub"></p></div>
    <input type="search" id="outputsFilter" name="research-title-filter" autocomplete="off"
           placeholder="Filter by title&hellip;" oninput="debouncedOutputs()"
           style="padding:9px 13px;border:1px solid var(--line);border-radius:9px;min-width:220px">
  </div>
  <div class="card"><table>
    <thead><tr><th>Title</th><th>Program / Year</th><th>Access</th><th>Actions</th></tr></thead>
    <tbody id="outputsBody"></tbody></table></div>
</section>`,

requests: `<section class="page" id="page-requests">
  <div class="page-head"><div><h2>View requests</h2><p>Approve or decline access to restricted works</p></div></div>
  <div class="card"><table>
    <thead><tr><th>Requester</th><th>Research output</th><th>Purpose</th><th>Requested</th><th>Decision</th></tr></thead>
    <tbody id="requestsBody"></tbody></table></div>
</section>`,

agenda: `<section class="page" id="page-agenda">
  <div class="page-head">
    <div><h2>Research agenda</h2><p id="agendaSub">Institutional research priorities used to classify outputs</p></div>
    <button class="btn btn-primary btn-sm" id="newAgendaBtn" onclick="openAgendaModal()">+ New agenda tag</button>
  </div>
  <div class="card"><table>
    <thead><tr><th>Agenda</th><th>Description</th><th>Submitted by</th><th>Tagged</th><th>Created</th><th>Status</th><th class="ag-actions">Actions</th></tr></thead>
    <tbody id="agendaBody"></tbody></table></div>
</section>`,

accounts: `<section class="page" id="page-accounts">
  <div class="page-head">
    <div><h2 id="accountsTitle">Accounts &amp; roles</h2><p id="accountsSub">Manage users and role assignments</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <button class="btn btn-primary btn-sm" id="singleStudentBtn" onclick="openSingleStudentModal()">+ Add single student</button>
      <button class="btn btn-ghost btn-sm"   id="classListBtn"  onclick="openModal('classListModal')">&#8679; Upload class list</button>
      <button class="btn btn-ghost btn-sm"   id="facultyStatusBtn" onclick="openFacultyStatusFlow()">Set faculty account status</button>
      <button class="btn btn-primary btn-sm" id="newAccountBtn" onclick="openAccountModal()">+ New faculty</button>
    </div>
  </div>
  <div class="card">
    <div class="field" id="accountProgramFilter" style="display:none;max-width:300px;margin-bottom:16px">
      <label for="accountProgramSelect">Filter accounts by program</label>
      <select id="accountProgramSelect" onchange="renderAccounts()">
        <option value="">All programs</option>
      </select>
    </div>
    <table>
    <thead><tr><th>Name</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody id="accountsBody"></tbody></table></div>
</section>`,

logs: `<section class="page" id="page-logs">
  <div class="page-head"><div><h2>Activity logs</h2><p>Audit trail of every action in the repository</p></div>
    <div class="log-integrity-actions"><span id="logIntegrityStatus" role="status" aria-live="polite"></span>
      <button class="btn btn-ghost btn-sm" onclick="verifyAuditLogChain()">Verify log integrity</button>
      <button class="btn btn-ghost btn-sm" onclick="location.href='api/report.php?scope=all'">Export CSV</button></div></div>
  <div class="card">
    <div class="log-filter" id="logFilter">
      <button class="on" data-f="all"  onclick="filterLogs(this)">All</button>
      <button data-f="research" onclick="filterLogs(this)">Research</button>
      <button data-f="access"   onclick="filterLogs(this)">Access</button>
      <button data-f="account"  onclick="filterLogs(this)">Accounts</button>
    </div>
    <div class="log-search-controls">
      <div class="field" style="margin:0"><label for="logSearch">Search activity</label><input id="logSearch" name="activity_search_term" type="search" autocomplete="new-password" autocapitalize="off" spellcheck="false" placeholder="Actor, action, email, or details" onkeydown="if(event.key==='Enter')searchLogs()"></div>
      <div class="field" style="margin:0"><label for="logFrom">From</label><input id="logFrom" type="date"></div>
      <div class="field" style="margin:0"><label for="logTo">To</label><input id="logTo" type="date"></div>
      <button class="btn btn-primary btn-sm" onclick="searchLogs()">Search</button>
      <button class="btn btn-ghost btn-sm" onclick="clearLogSearch()">Clear</button>
    </div>
    <div id="logsBody"></div>
  </div>
</section>`,

settings: `<section class="page" id="page-settings">
  <div class="page-head"><div><h2>Account settings</h2><p>Update your sign-in credentials</p></div></div>
  <div class="card" style="max-width:480px"><h3>Change password</h3>
    <div class="field"><label for="pwCur">Current password</label><input type="password" id="pwCur" autocomplete="current-password"></div>
    <div class="field"><label for="pwNew">New password</label><input type="password" id="pwNew" autocomplete="new-password">
      <div class="hint">At least 8 characters and one number</div></div>
    <div class="field"><label for="pwConf">Confirm new password</label><input type="password" id="pwConf" autocomplete="new-password"></div>
    <button class="btn btn-primary" id="pwRequestBtn" onclick="requestPasswordCode()">Send verification code</button>
    <div id="pwCodeStep" style="display:none;margin-top:20px;padding-top:18px;border-top:1px solid var(--line)">
      <p id="pwCodeMessage" style="font-size:13px;color:var(--muted);margin-bottom:12px">Enter the 6-digit code sent to your account email. It expires in 10 minutes.</p>
      <div class="field"><label for="pwCode">Email verification code</label>
        <input type="text" id="pwCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="6-digit code"></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button class="btn btn-primary" id="pwConfirmBtn" onclick="confirmPasswordCode()">Confirm code and change password</button>
        <button class="btn btn-ghost" id="pwResendBtn" onclick="requestPasswordCode()">Send another code</button>
      </div>
    </div>
  </div>
</section>`
};

const MODALS = `
<div class="modal-bg" id="viewerModal"><div class="modal wide">
  <h3 id="vTitle">&mdash;</h3><div class="viewer-meta" id="vMeta"></div>
  <div class="viewer-abstract"><b>Abstract</b><span id="vAbstract"></span></div>
  <div class="viewer-doc"><div class="pdf-ic">DOC</div>
    <div style="flex:1"><select id="vFileSelect" style="max-width:100%"></select><div style="font-size:12px;color:var(--faint)" id="vPages"></div></div>
    <button class="btn btn-ghost btn-sm" id="vOpenBtn">Open full text</button></div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Close</button></div></div></div>

<div class="modal-bg" id="qrPreviewModal" onclick="if(event.target === this) closeModals()"><div class="modal qr-preview-modal">
  <h3 id="qrPreviewTitle">Scan abstract</h3>
  <p>Point a QR reader at this enlarged code. It contains the research title and abstract as plain text, not a website URL.</p>
  <img id="qrPreviewImg" src="" alt="Enlarged offline abstract QR code">
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Close</button></div>
</div></div>

<div class="modal-bg" id="editModal"><div class="modal wide">
  <h3>Update research information</h3>
  <input type="hidden" id="edId">
  <div class="field"><label>Title</label><input type="text" id="edTitle"></div>
  <div class="field"><label>Authors</label><input type="text" id="edAuthors" placeholder="Comma separated"></div>
  <div class="grid-2">
    <div class="field"><label>Year completed</label><input type="number" id="edYear" min="1990" max="2100"></div>
    <div class="field"><label>Program</label><select id="edProgram"></select></div>
  </div>
  <div class="field"><label>Keywords</label><input type="text" id="edKeywords"></div>
  <div class="field"><label>Research agenda</label><div class="chip-row" id="edAgendaChips"></div></div>
  <div class="field"><label>Abstract</label><textarea rows="4" id="edAbstract"></textarea></div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-primary" onclick="saveOutput()">Save changes</button></div></div></div>

<div class="modal-bg" id="requestModal"><div class="modal">
  <h3>Request to view</h3>
  <p style="color:var(--muted);font-size:13.5px;margin-bottom:14px" id="rqTitle"></p>
  <input type="hidden" id="rqId">
  <div class="field"><label>Purpose of the request</label>
    <textarea rows="3" id="rqPurpose" placeholder="e.g. Related literature for my thesis on&hellip;"></textarea>
    <div class="hint">The adviser reads this before deciding.</div></div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-primary" onclick="sendRequest()">Send request</button></div></div></div>

<div class="modal-bg" id="agendaModal"><div class="modal">
  <h3 id="agendaModalTitle">New research agenda tag</h3>
  <input type="hidden" id="agId">
  <div class="field"><label for="agName">Agenda title</label><input type="text" id="agName" maxlength="150" required placeholder="e.g. Coastal Resource Management"></div>
  <div class="field"><label for="agDesc">Description</label><input type="text" id="agDesc" maxlength="255" placeholder="What kinds of studies fall under this agenda"></div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-primary" onclick="saveAgenda()">Save</button></div></div></div>

<div class="modal-bg" id="accountModal"><div class="modal">
  <h3>Create faculty account</h3>
  <div class="grid-2">
    <div class="field"><label>Faculty ID number</label><input type="text" id="acIdNo" placeholder="FAC-0123"></div>
    <div class="field"><label>Program</label><select id="acProgram"></select></div>
  </div>
  <div class="field"><label for="acFirstName">First name</label><input type="text" id="acFirstName" maxlength="60" required placeholder="First name"></div>
  <div class="grid-2">
    <div class="field"><label for="acMiddleInitial">Middle initial <span class="hint" style="display:inline">(optional)</span></label><input type="text" id="acMiddleInitial" maxlength="2" placeholder="M."></div>
    <div class="field"><label for="acLastName">Last name</label><input type="text" id="acLastName" maxlength="60" required placeholder="Last name"></div>
  </div>
  <div class="field"><label for="acEmail">Institutional email</label>
    <div style="display:flex;align-items:center;gap:8px"><input type="text" id="acEmail" maxlength="64" required autocomplete="off" placeholder="username" style="flex:1;min-width:0">
      <span style="white-space:nowrap;color:var(--muted)">@hnu.edu.ph</span></div>
  </div>
  <div id="accountCreateResult" style="display:none;margin:12px 0;padding:12px;border:1px solid var(--line);border-radius:8px">
    <p id="accountCreateMessage" style="margin:0 0 8px"></p>
    <strong>Temporary password: <code id="accountTempPassword" style="user-select:all"></code></strong>
    <p style="font-size:12px;color:var(--muted);margin:8px 0 0">Save this password before closing. The user must change it after signing in.</p>
  </div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-primary" onclick="createAccount()">Create account</button></div></div></div>

<div class="modal-bg" id="resetPasswordModal"><div class="modal">
  <h3>Temporary password</h3>
  <p id="resetPasswordMessage" style="color:var(--muted);font-size:13.5px;margin-bottom:14px"></p>
  <div class="field"><label for="resetPasswordValue">One-time temporary password</label>
    <input type="text" id="resetPasswordValue" readonly autocomplete="off" spellcheck="false" style="font-family:monospace;user-select:all">
    <div class="hint">The account must change this password at the next sign-in. This password will not be available again from the dashboard.</div>
  </div>
  <div class="actions"><button class="btn btn-ghost" onclick="copyResetPassword()">Copy password</button>
    <button class="btn btn-primary" onclick="closeModals()">Done</button></div>
</div></div>

<div class="modal-bg" id="facultyStatusModal"><div class="modal">
  <h3>Set faculty account status</h3>
  <div class="field"><label for="facultyStatus">Choose a status</label>
    <select id="facultyStatus" onchange="showFacultyStatusCandidates()">
      <option value="">Select Active, Inactive, or Retired</option>
      <option value="active">Active</option>
      <option value="inactive">Inactive</option>
      <option value="retired">Retired</option>
    </select>
  </div>
  <div class="field" id="facultyCandidatesField" style="display:none">
    <label id="facultyCandidatesLabel" for="facultyStatusMember">Select a faculty member</label>
    <select id="facultyStatusMember" onchange="updateFacultyStatusConfirm()"></select>
    <div class="hint" id="facultyCandidatesHint"></div>
  </div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-primary" id="facultyStatusConfirmBtn" onclick="confirmFacultyStatus()" disabled>Confirm Selection</button></div>
</div></div>

<div class="modal-bg" id="classListModal"><div class="modal">
  <h3>Upload class list</h3>
  <div class="field"><label for="clSection">Existing section</label><select id="clSection" onchange="clearTypedSection('cl')"></select></div>
  <div class="adviser-section-fields" id="clTypedSectionFields" style="display:none">
    <div class="field"><label for="clSubject">Subject code or name</label><input id="clSubject" maxlength="150" placeholder="e.g. CS 101 — Introduction to Computing" oninput="clearExistingSection('cl')"></div>
    <div class="field"><label for="clSectionCode">Section letter</label><input id="clSectionCode" maxlength="30" placeholder="e.g. A" oninput="clearExistingSection('cl')"></div>
    <div class="hint">Choose an existing section above, or enter a subject and section letter to create or reuse one.</div>
  </div>
  <div class="field"><label>CSV file</label><input type="file" id="clFile" accept=".csv">
    <div class="hint">Columns: stud_id_no, name, email &mdash; the student number becomes the temporary password</div></div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-primary" onclick="uploadClassList()">Upload</button></div></div></div>

<div class="modal-bg" id="singleStudentModal"><div class="modal">
  <h3>Add a single student</h3>
  <div class="field"><label for="singleStudentSection">Existing section</label><select id="singleStudentSection" onchange="clearTypedSection('singleStudent')" required></select></div>
  <div class="adviser-section-fields" id="singleStudentTypedSectionFields" style="display:none">
    <div class="field"><label for="singleStudentSubject">Subject code or name</label><input id="singleStudentSubject" maxlength="150" placeholder="e.g. CS 101 — Introduction to Computing" oninput="clearExistingSection('singleStudent')"></div>
    <div class="field"><label for="singleStudentSectionCode">Section letter</label><input id="singleStudentSectionCode" maxlength="30" placeholder="e.g. A" oninput="clearExistingSection('singleStudent')"></div>
    <div class="hint">Choose an existing section above, or enter a subject and section letter to create or reuse one.</div>
  </div>
  <div class="field"><label for="singleStudentId">Student ID number</label>
    <input type="text" id="singleStudentId" maxlength="20" required autocomplete="off" placeholder="Student number">
    <div class="hint">The student number is used as a temporary password; the student must change it at first sign-in.</div>
  </div>
  <div class="field"><label for="singleStudentName">Full name</label>
    <input type="text" id="singleStudentName" maxlength="120" required autocomplete="name" placeholder="Surname, First name">
  </div>
  <div class="field"><label for="singleStudentEmail">Institutional email</label>
    <input type="email" id="singleStudentEmail" maxlength="120" required autocomplete="email" placeholder="student@hnu.edu.ph">
  </div>
  <div id="singleStudentResult" style="display:none;margin:12px 0;padding:12px;border:1px solid var(--line);border-radius:8px">
    <p id="singleStudentMessage" style="margin:0 0 8px"></p>
    <strong>Temporary password: <code id="singleStudentTempPassword" style="user-select:all"></code></strong>
    <p style="font-size:12px;color:var(--muted);margin:8px 0 0">Save this password before closing. It will not be available again.</p>
  </div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
    <button class="btn btn-primary" onclick="createSingleStudent()">Create student</button></div>
</div></div>

<div class="modal-bg" id="confirmModal"><div class="modal">
  <h3 id="confirmTitle">Are you sure?</h3>
  <div class="confirm-body" id="confirmBody"></div>
  <div class="actions"><button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-danger" id="confirmBtn">Confirm</button></div></div></div>

<div class="modal-bg" id="reportModal"><div class="modal wide">
  <h3>Generate report</h3>
  <div class="field"><label>Report scope</label><select id="rpScope" onchange="updateReportScopeFields()">
    <option value="all">All research outputs</option>
    <option value="program">Summary by program</option>
    <option value="agenda">Summary by research agenda</option>
    <option value="requests">View request history</option></select></div>
  <div class="grid-2">
    <div class="field"><label for="rpCollege">College</label><select id="rpCollege" onchange="reportCollegeChanged()"><option value="">All colleges</option></select></div>
    <div class="field"><label for="rpProgram">Program</label><select id="rpProgram"><option value="">All programs</option></select></div>
    <div class="field"><label for="rpYearFrom">Year completed from</label><input type="number" id="rpYearFrom" min="1900" max="2200" placeholder="Any year"></div>
    <div class="field"><label for="rpYearTo">Year completed to</label><input type="number" id="rpYearTo" min="1900" max="2200" placeholder="Any year"></div>
    <div class="field"><label for="rpUploadFrom">Upload date from</label><input type="date" id="rpUploadFrom"></div>
    <div class="field"><label for="rpUploadTo">Upload date to</label><input type="date" id="rpUploadTo"></div>
    <div class="field"><label for="rpAccess">Access level</label><select id="rpAccess">
      <option value="">All access levels</option><option value="public">Public</option><option value="restricted">Restricted</option>
    </select></div>
    <div class="field"><label for="rpWorkStatus">Research status</label><select id="rpWorkStatus">
      <option value="all">All statuses</option><option value="active">Active</option><option value="archived">Archived</option>
    </select></div>
  </div>
  <div class="grid-2" id="reportRequestDateFields" style="display:none">
    <div class="field"><label for="rpRequestFrom">Request submitted after</label><input type="date" id="rpRequestFrom"></div>
    <div class="field"><label for="rpRequestTo">Request submitted before</label><input type="date" id="rpRequestTo"></div>
  </div>
  <p class="hint">Filters apply to this report only. Adviser reports remain limited to research they advise.</p>
  <div class="actions"><button class="btn btn-ghost" onclick="resetReportFilters()">Clear filters</button>
  <button class="btn btn-ghost" onclick="closeModals()">Cancel</button>
  <button class="btn btn-primary" onclick="runReport()">Download CSV</button></div></div></div>

<div class="toast" id="toast" role="status">Done</div>`;

/* ------------------ STATE ------------------ */
let cfg = null;
let LOOKUPS = { programs: [], agenda: [], years: [], sections: [] };
let UPLOAD_AUTHORS_SELECTED = [];
let UPLOAD_AUTHORS_DEFAULTED = false;
let UPLOAD_KEYWORDS_SELECTED = [];
let LAST_RESULTS = [], AGENDA_CACHE = [], OUTPUT_CACHE = [], EDIT_AGENDA = new Set();

/* ------------------ INIT ------------------ */
async function initApp(roleKey) {
  cfg = ROLES[roleKey] || ROLES.student;
  const pages = cfg.nav.filter(n => n.page).map(n => n.page);
  document.getElementById('pages').innerHTML = pages.map(p => SECTIONS[p]).join('') + MODALS;
  const outputsFilter = document.getElementById('outputsFilter');
  if (outputsFilter) outputsFilter.value = '';

  document.getElementById('roleName').textContent  = cfg.label;
  document.getElementById('whoName').textContent   = SESSION.name;
  document.getElementById('whoRole').textContent   = cfg.label;
  document.getElementById('avatarTxt').textContent = initials(SESSION.name);

  buildNav();
  document.querySelectorAll('.modal-bg').forEach(m =>
    m.addEventListener('click', e => { if (e.target === m) closeModals(); }));
  document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModals(); });

  await loadLookups();
  showPage(cfg.home);
  if (pages.includes('requests')) loadRequests();     // fills the sidebar badge
}

function initials(name) {
  return String(name || '').replace(/^Prof\.\s*/i, '')
    .split(/[\s.,]+/).filter(Boolean).slice(0, 2).map(x => x[0]).join('').toUpperCase();
}

function buildNav() {
  const nav = document.getElementById('navList');
  nav.innerHTML = '';
  cfg.nav.forEach(item => {
    if (item.sec) {
      const d = document.createElement('div');
      d.className = 'nav-sec'; d.textContent = item.sec;
      nav.appendChild(d); return;
    }
    const b = document.createElement('button');
    b.innerHTML = `<span aria-hidden="true">${item.icon}</span> ${item.label}`;
    if (item.badge) {
      const s = document.createElement('span');
      s.className = 'badge'; s.id = 'reqBadge'; s.style.display = 'none';
      b.appendChild(s);
    }
    b.dataset.page = item.page;
    b.onclick = () => showPage(item.page);
    nav.appendChild(b);
  });
}

/* Each page fetches its own data the moment it is opened. */
function showPage(id) {
  document.querySelectorAll('.page').forEach(p => p.classList.remove('active'));
  const el = document.getElementById('page-' + id);
  if (el) el.classList.add('active');
  document.querySelectorAll('.nav button').forEach(b => b.classList.toggle('active', b.dataset.page === id));
  closeSidebar();
  window.scrollTo({ top: 0 });

  ({
    stats:    () => { loadStats(); loadRequestHistory(); },
    search:   renderResults,
    outputs:  renderOutputs,
    requests: loadRequests,
    agenda:   renderAgenda,
    accounts: loadAccounts,
    logs:     () => renderLogs('all'),
  }[id] || (() => {}))();
}
function openSidebar()  { document.getElementById('sidebar').classList.add('open');    document.getElementById('scrim').classList.add('on'); }
function closeSidebar() { document.getElementById('sidebar').classList.remove('open'); document.getElementById('scrim').classList.remove('on'); }

/* ------------------ LOOKUPS ------------------ */
function groupedProgramOptions(programs, valueKey = 'id') {
  const groups = new Map();
  programs.forEach(program => {
    const college = program.college || 'Other programs';
    if (!groups.has(college)) groups.set(college, []);
    groups.get(college).push(program);
  });
  return [...groups.entries()].map(([college, grouped]) =>
    `<optgroup label="${esc(college)}">${grouped.map(program =>
      `<option value="${esc(program[valueKey])}">${esc(program.code)} &mdash; ${esc(program.name)}</option>`
    ).join('')}</optgroup>`
  ).join('');
}

function programLabel(code, name) {
  return name ? `${code} — ${name}` : code;
}

function collegeOptions(programs) {
  const colleges = new Map();
  programs.forEach(program => colleges.set(String(program.college_id), program.college));
  return [...colleges.entries()].sort((a, b) => a[1].localeCompare(b[1]));
}

function populateCollegeSelect(id) {
  const select = document.getElementById(id);
  if (!select) return;
  const selected = select.value;
  select.innerHTML = '<option value="">All colleges</option>' +
    collegeOptions(LOOKUPS.programs).map(([collegeId, name]) =>
      `<option value="${esc(collegeId)}">${esc(name)}</option>`
    ).join('');
  select.value = selected;
}

function populateFilteredProgramSelect(selectId, collegeId, preserve = true) {
  const select = document.getElementById(selectId);
  if (!select) return;
  const selected = preserve ? select.value : '';
  const programs = LOOKUPS.programs.filter(program =>
    !collegeId || String(program.college_id) === String(collegeId)
  );
  select.innerHTML = '<option value="">All programs</option>' +
    groupedProgramOptions(programs, 'id');
  if (programs.some(program => String(program.id) === selected)) select.value = selected;
}

function dashboardCollegeChanged() {
  populateFilteredProgramSelect('dashProgram', document.getElementById('dashCollege').value, false);
  applyDashboardFilters();
}

function reportCollegeChanged() {
  populateFilteredProgramSelect('rpProgram', document.getElementById('rpCollege').value, false);
}

async function loadLookups() {
  const d = await API.get('lookups.php');
  if (!d.ok) return;
  LOOKUPS = d;
  if (!UPLOAD_AUTHORS_DEFAULTED) {
    const uploader = (d.authors || []).find(author => String(author.id) === String(SESSION.userId));
    if (uploader) {
      UPLOAD_AUTHORS_SELECTED = [uploader];
      UPLOAD_AUTHORS_DEFAULTED = true;
    }
  }
  renderUploadAuthorOptions();
  renderUploadKeywords();
  const fill = (id, html) => { const el = document.getElementById(id); if (el) el.innerHTML = html; };

  populateCollegeSelect('dashCollege');
  populateCollegeSelect('rpCollege');
  populateFilteredProgramSelect('dashProgram', document.getElementById('dashCollege')?.value || '');
  populateFilteredProgramSelect('rpProgram', document.getElementById('rpCollege')?.value || '');

  const progFilter = groupedProgramOptions(d.programs, 'code');
  const progSelect = groupedProgramOptions(d.programs, 'id');

  fill('fProgram', '<option value="">All programs</option>' + progFilter);
  fill('fYear',    '<option value="">All years</option>' + d.years.map(y => `<option>${y}</option>`).join(''));
  fill('fAgenda',  '<option value="">All research agenda</option>'
                   + d.agenda.map(a => `<option value="${esc(a.name)}">${esc(a.name)}</option>`).join(''));
  fill('fAuthor', '<option value="">All authors</option>'
                  + d.authors.map(a => `<option value="${esc(a.id)}">${esc(a.name)}</option>`).join(''));
  fill('fKeyword', '<option value="">All keyword tags</option>'
                   + (d.popularKeywords || []).map(k => `<option value="${esc(k.name)}">${esc(k.name)}</option>`).join(''));

  fill('upProgram', '<option value="">Choose a program</option>' + progSelect);
  fill('edProgram', progSelect);
  const accountPrograms = SESSION.baseRole === 'program_head'
    ? d.programs.filter(p => Number(p.id) === Number(SESSION.progId))
    : d.programs;
  fill('acProgram', '<option value="">Choose a program</option>'
    + groupedProgramOptions(accountPrograms, 'id'));
  document.getElementById('acProgram').disabled = SESSION.baseRole === 'program_head';
  fill('upAgenda',  d.agenda.map(a => `<option value="${a.id}">${esc(a.name)}</option>`).join(''));
  fill('clSection', '<option value="">Choose an existing section</option>'
    + d.sections.map(s => `<option value="${s.id}">${esc(s.code)}</option>`).join(''));
  fill('singleStudentSection', '<option value="">Choose a section</option>'
    + d.sections.map(s => `<option value="${s.id}">${esc(s.code)}</option>`).join(''));
  const isAdviser = ['class_adviser', 'technical_adviser'].includes(SESSION.role);
  document.querySelectorAll('.adviser-section-fields').forEach(el => {
    el.style.display = isAdviser ? 'block' : 'none';
  });

  const y = new Date().getFullYear();
  fill('upYear', Array.from({ length: 7 }, (_, i) => `<option>${y - i}</option>`).join(''));
}

/* ------------------ DASHBOARD ------------------ */
async function loadStats() {
  const d = await API.get('stats.php', {
    college_id: document.getElementById('dashCollege')?.value || '',
    program_id: document.getElementById('dashProgram')?.value || '',
    year_from: document.getElementById('dashYearFrom')?.value || '',
    year_to: document.getElementById('dashYearTo')?.value || '',
    access: document.getElementById('dashAccess')?.value || '',
    work_status: document.getElementById('dashWorkStatus')?.value || 'active',
  });
  if (!d.ok) { toast(d.msg || 'Could not load analytics', 'err'); return; }
  const s = d.stats;

  setText('sTotal',    Number(s.total).toLocaleString());
  setText('sTotalD',   `${s.newThisMonth} uploaded this month`);
  setText('sSearch',   s.searchesWeek);
  setText('sSearchD',  s.searchDelta >= 0
    ? `\u25B2 ${s.searchDelta}% vs last week`
    : `\u25BC ${Math.abs(s.searchDelta)}% vs last week`);
  setText('sPending',  s.pending);
  setText('sPendingD', s.stalePending ? `${s.stalePending} older than 3 days` : 'none overdue');
  setText('sSem',      s.semester);

  const collegeGroups = new Map();
  d.byProgram.forEach(program => {
    if (!collegeGroups.has(program.college)) collegeGroups.set(program.college, []);
    collegeGroups.get(program.college).push(program);
  });
  const maxProgramCount = Math.max(1, ...d.byProgram.map(program => program.value));
  document.getElementById('barsBox').innerHTML = collegeGroups.size
    ? [...collegeGroups.entries()].map(([college, programs]) => {
        const collegeTotal = programs.reduce((sum, program) => sum + program.value, 0);
        return `<details class="program-college">
          <summary><span>${esc(college)}</span>
            <span class="program-college-meta">${collegeTotal} output${collegeTotal === 1 ? '' : 's'}
              <small>${programs.length} programs</small></span></summary>
          <div class="program-college-list">${programs.map(program => `
            <div class="program-stat">
              <div class="program-stat-main"><strong>${esc(program.code)}</strong><span>${esc(program.name)}</span></div>
              <b class="program-stat-count">${program.value}</b>
              <div class="program-stat-track"><span style="width:${Math.round((program.value / maxProgramCount) * 100)}%"></span></div>
            </div>`).join('')}
          </div>
        </details>`;
      }).join('')
    : '<p style="color:var(--muted);font-size:13px">No programs are configured yet.</p>';

  document.getElementById('trendBox').innerHTML = sparkline(d.trend);

  document.getElementById('topViewedBody').innerHTML = d.topViewed.length
    ? d.topViewed.map(t => `<tr><td>${esc(t.title)}</td><td>${esc(programLabel(t.program, t.programName))}</td>
        <td style="text-align:right"><span class="tag">${t.views}</span></td></tr>`).join('')
    : rowMsg(3, 'No views recorded yet.');

  document.getElementById('byAgendaBody').innerHTML = d.byAgenda.length
    ? d.byAgenda.map(a => `<tr><td><span class="tag gold">${esc(a.label)}</span></td>
        <td style="text-align:right">${a.value}</td></tr>`).join('')
    : rowMsg(2, 'No agenda tags yet.');
}

function applyDashboardFilters() {
  loadStats();
  loadRequestHistory();
}

function clearDashboardFilters() {
  document.getElementById('dashCollege').value = '';
  populateFilteredProgramSelect('dashProgram', '', false);
  document.getElementById('dashYearFrom').value = '';
  document.getElementById('dashYearTo').value = '';
  document.getElementById('dashAccess').value = '';
  document.getElementById('dashWorkStatus').value = 'active';
  document.getElementById('dashRequestFrom').value = '';
  document.getElementById('dashRequestTo').value = '';
  applyDashboardFilters();
}

async function loadRequestHistory() {
  const body = document.getElementById('requestHistoryBody');
  if (!body) return;
  body.innerHTML = '<tr><td colspan="6" class="loading">Loading request history…</td></tr>';
  const d = await API.get('request_history.php', {
    college_id: document.getElementById('dashCollege')?.value || '',
    program_id: document.getElementById('dashProgram')?.value || '',
    year_from: document.getElementById('dashYearFrom')?.value || '',
    year_to: document.getElementById('dashYearTo')?.value || '',
    access: document.getElementById('dashAccess')?.value || '',
    work_status: document.getElementById('dashWorkStatus')?.value || 'active',
    request_from: document.getElementById('dashRequestFrom')?.value || '',
    request_to: document.getElementById('dashRequestTo')?.value || '',
  });
  if (!d.ok) {
    body.innerHTML = `<tr><td colspan="6" style="color:var(--muted)">${esc(d.msg || 'Request history is unavailable.')}</td></tr>`;
    return;
  }
  body.innerHTML = d.results.length ? d.results.map(r => {
    const tone = r.status === 'accepted' ? 'tag' : (r.status === 'rejected' ? 'tag red' : 'tag gold');
    const status = r.status.charAt(0).toUpperCase() + r.status.slice(1);
    const person = (name, email) => `<b>${esc(name || 'Unknown')}</b>${email ? `<div style="font-size:12px;color:var(--muted)">${esc(email)}</div>` : ''}`;
    const decisionDetails = r.decidedAt
      ? `<div>${esc(r.decidedAt)}</div>${r.decisionNote ? `<div style="font-size:12px;color:var(--muted)">Note: ${esc(r.decisionNote)}</div>` : ''}${r.accessExpires ? `<div style="font-size:12px;color:var(--muted)">Access until: ${esc(r.accessExpires)}</div>` : ''}`
      : '<span style="color:var(--muted)">Awaiting decision</span>';
    return `<tr>
      <td><b>${esc(r.title)}</b><div style="font-size:12px;color:var(--muted)">Request #${r.id} · ${esc(r.purpose)}</div></td>
      <td>${person(r.requester, r.requesterEmail)}</td>
      <td>${person(r.sentTo, r.sentToEmail)}</td>
      <td><span class="${tone}">${esc(status)}</span><div style="font-size:12px;color:var(--muted)">${esc(r.requestedAt)}</div></td>
      <td>${decisionDetails}</td>
      <td>${r.decider ? person(r.decider, r.deciderEmail) : '<span style="color:var(--muted)">&mdash;</span>'}</td>
    </tr>`;
  }).join('') : '<tr><td colspan="6" style="color:var(--muted)">No view requests match these filters.</td></tr>';
}

function exportRequestHistory() {
  const params = new URLSearchParams({
    scope: 'requests',
    college_id: document.getElementById('dashCollege')?.value || '',
    program_id: document.getElementById('dashProgram')?.value || '',
    year_from: document.getElementById('dashYearFrom')?.value || '',
    year_to: document.getElementById('dashYearTo')?.value || '',
    access: document.getElementById('dashAccess')?.value || '',
    work_status: document.getElementById('dashWorkStatus')?.value || 'active',
    request_from: document.getElementById('dashRequestFrom')?.value || '',
    request_to: document.getElementById('dashRequestTo')?.value || '',
  });
  location.href = `api/report.php?${params.toString()}`;
}

function sparkline(values) {
  if (!values || values.length < 2)
    return '<p style="color:var(--muted);font-size:13px">Not enough search activity to chart yet.</p>';
  const max = Math.max(...values, 1);
  const w = 460, h = 170, padL = 34, padB = 30, padT = 18;
  const stepX = (w - padL - 14) / (values.length - 1);
  const pts = values.map((v, i) => {
    const x = padL + i * stepX;
    const y = padT + (h - padT - padB) * (1 - v / max);
    return `${x.toFixed(0)},${y.toFixed(0)}`;
  });
  const dots = pts.map(p => { const [x, y] = p.split(','); return `<circle cx="${x}" cy="${y}" r="3.5"/>`; }).join('');
  const last = pts[pts.length - 1].split(',');
  return `<svg class="trend" viewBox="0 0 ${w} ${h}" role="img" aria-label="Weekly search activity">
    <g stroke="#E9EDE7" stroke-width="1">
      <line x1="${padL}" y1="20"  x2="${w - 10}" y2="20"/>
      <line x1="${padL}" y1="60"  x2="${w - 10}" y2="60"/>
      <line x1="${padL}" y1="100" x2="${w - 10}" y2="100"/>
      <line x1="${padL}" y1="140" x2="${w - 10}" y2="140"/></g>
    <polyline fill="none" stroke="#245A44" stroke-width="2.5" stroke-linejoin="round" points="${pts.join(' ')}"/>
    <g fill="#245A44">${dots}</g>
    <circle cx="${last[0]}" cy="${last[1]}" r="4.5" fill="#B8912F"/>
    <text x="${Math.max(0, +last[0] - 12)}" y="${Math.max(14, +last[1] - 12)}"
          fill="#8F6F1F" font-size="11" font-weight="600">${values[values.length - 1]}</text>
  </svg>`;
}

/* ------------------ SEARCH ------------------ */
let searchTimer;
let searchRequestId = 0;
let activeSearchMode = 'keyword';
function debouncedSearch() {
  activeSearchMode = 'keyword';
  searchRequestId++;
  clearTimeout(searchTimer);
  searchTimer = setTimeout(renderResults, 300);
}

function paperRow(p, similarity) {
  const act = p.restricted && !p.canOpen
    ? `<button class="btn btn-ghost btn-sm" style="margin-top:9px" onclick="openRequest(${p.id})">Request to view</button>` : '';
  const m   = similarity != null ? `<span class="match">Similarity ${similarity}</span>` : '';
  const agendaTags = p.agenda ? `<span class="tag gold">${esc(p.agenda)}</span>` : '';
  const authors = String(p.authors || '').split(' · ').filter(Boolean)
    .map(author => `<span class="tag grey">${esc(author)}</span>`).join('');
  const keywords = (p.keywords || []).map(keyword => `<span class="tag keyword-tag">${esc(keyword)}</span>`).join('');
  const accessTag = `<span class="tag ${p.restricted ? 'red' : 'green'}">${p.restricted ? 'Restricted' : 'Public'}</span>`;
  const abstract = p.abstract || 'No abstract on file.';
  const abstractText = abstract;
  const fullAbstractLink = !p.restricted && abstract.length > 240
    ? `<a class="result-abstract-link" href="#" onclick="openViewer(${p.id});return false">Read full abstract</a>` : '';
  return `<div class="result">
    <h4><a href="#" onclick="openViewer(${p.id});return false">${esc(p.title)}</a>${m}</h4>
    <div class="meta result-tags">${authors || '<span class="tag grey">Author not listed</span>'}
      <span class="tag grey">${esc(programLabel(p.program, p.programName))}</span>
      <span class="tag grey">${esc(p.year)}</span>${agendaTags}${accessTag}${keywords}</div>
    <p class="result-abstract">${esc(abstractText)}</p>${fullAbstractLink}${act}</div>`;
}

function plainTextQrDataUrl(title, text, cellSize, margin) {
  const content = formatResearchAbstractQrPayload(title, text);
  if (qrcode.stringToBytes(content).length > 2953) {
    throw new Error('This abstract document is too long for one QR code (maximum 2,953 UTF-8 bytes).');
  }
  const qr = qrcode(0, 'L');
  qr.addData(content, 'Byte');
  qr.make();
  return qr.createDataURL(cellSize, margin);
}

function renderResultQrs() {
  const images = document.querySelectorAll('.result-qr img[data-qr-id]');
  const render = img => {
    const result = LAST_RESULTS.find(p => String(p.id) === img.dataset.qrId);
    if (!result) return;
    try {
      img.src = plainTextQrDataUrl(result.title, result.abstract, 5, 4);
    } catch (error) {
      img.style.display = 'none';
      img.nextElementSibling.textContent = qrErrorMessage(error);
    }
  };
  if (typeof IntersectionObserver === 'undefined') {
    images.forEach(render);
    return;
  }
  const observer = new IntersectionObserver((entries, currentObserver) => {
    entries.filter(entry => entry.isIntersecting).forEach(entry => {
      render(entry.target);
      currentObserver.unobserve(entry.target);
    });
  });
  images.forEach(img => observer.observe(img));
}

function showQrPreview(dataUrl, title) {
  if (!dataUrl) return;
  document.getElementById('qrPreviewTitle').textContent =
    title ? `Scan abstract: ${title}` : 'Scan abstract text';
  document.getElementById('qrPreviewImg').src = dataUrl;
  openModal('qrPreviewModal');
}

function openResultQr(id) {
  const result = LAST_RESULTS.find(p => p.id === id);
  if (!result) return;
  try {
    showQrPreview(plainTextQrDataUrl(result.title, result.abstract, 5, 4), result.title);
  } catch (error) {
    toast(qrErrorMessage(error), 'err');
  }
}

function qrErrorMessage(error) {
  return error && error.message ? error.message : String(error);
}

async function renderResults({ reveal = false } = {}) {
  const panel = document.getElementById('searchResults');
  if (!panel) return;
  clearTimeout(searchTimer);
  const requestId = ++searchRequestId;
  const title = document.getElementById('resultsTitle');
  const queryLabel = document.getElementById('resultsQuery');
  const meta = document.getElementById('resultsMeta');
  const box = document.getElementById('results');
  const intelligentQuery = document.getElementById('aiQuery').value.trim();
  const semantic = activeSearchMode === 'semantic' && intelligentQuery !== '';
  const query = semantic ? intelligentQuery : document.getElementById('kwQuery').value.trim();

  panel.classList.toggle('semantic-results', semantic);
  title.textContent = semantic ? 'Intelligent search results' : 'Traditional search results';
  queryLabel.hidden = !semantic;
  queryLabel.textContent = semantic ? `“${query}”` : '';
  meta.textContent = semantic ? 'Finding related research…' : 'Searching…';
  box.textContent = '';
  box.setAttribute('aria-busy', 'true');
  if (reveal) {
    title.focus({ preventScroll: true });
    panel.scrollIntoView({ block: 'start', inline: 'nearest' });
  }

  const d = await API.get(semantic ? 'semantic_search.php' : 'search.php', {
    q:       query,
    program: document.getElementById('fProgram').value,
    year:    document.getElementById('fYear').value,
    agenda:  document.getElementById('fAgenda').value,
    author:  document.getElementById('fAuthor').value,
    keyword: document.getElementById('fKeyword').value,
    access:  document.getElementById('fAccess').value,
  }).catch(() => ({ ok: false }));
  if (requestId !== searchRequestId) return;
  box.removeAttribute('aria-busy');
  if (!d.ok) {
    meta.textContent = 'Search unavailable';
    box.innerHTML = `<p class="empty">${esc(d.msg || 'Please try again.')}</p>`;
    return;
  }
  LAST_RESULTS = d.results;
  meta.textContent = `${d.count} research output${d.count === 1 ? '' : 's'} ${semantic && d.count ? 'ranked by similarity' : 'found'}`;
  box.innerHTML = d.count
    ? d.results.map(p => {
        const qrHtml = p.abstract ? `<div class="result-qr">
          <strong class="result-qr-title">${esc(p.title)}</strong>
          <button type="button" class="result-qr-button" onclick="openResultQr(${p.id})" aria-label="Enlarge QR code for ${esc(p.title)}">
            <img data-qr-id="${p.id}" alt="Offline text QR code for ${esc(p.title)}">
          </button>
          <span class="result-qr-hint">Tap to enlarge</span>
          <span role="status"></span>
        </div>` : '';
        return `
          <div class="result-item">
            <div class="result-item-main">${paperRow(p, semantic ? Number(p.similarity).toFixed(2) : null)}</div>
            ${qrHtml ? `<div class="result-qr-wrap">${qrHtml}</div>` : ''}
          </div>`;
      }).join('')
    : emptyBox('No matching research outputs', semantic
        ? 'Try rephrasing your question or using fewer filters.'
        : 'Try different keywords or use Intelligent search.');
  renderResultQrs();
}
function clearFilters() {
  activeSearchMode = 'keyword';
  document.getElementById('aiQuery').value = '';
  document.getElementById('kwQuery').value = '';
  ['fProgram', 'fYear', 'fAgenda', 'fAuthor', 'fKeyword', 'fAccess'].forEach(id => document.getElementById(id).value = '');
  renderResults();
}

async function runAiSearch() {
  const q = document.getElementById('aiQuery').value.trim();
  if (!q) { toast('Type a question first', 'err'); return; }
  activeSearchMode = 'semantic';
  await renderResults({ reveal: true });
}

/* ------------------ VIEWER ------------------ */
async function openViewer(id) {
  const d = await API.get('viewer.php', { id });
  if (!d.ok) { toast(d.msg || 'Could not open that output', 'err'); return; }
  const p = d.result;

  setText('vTitle', p.title);
  document.getElementById('vMeta').innerHTML =
    `<span class="tag grey">${esc(p.authors || 'Author not listed')}</span>
     <span class="tag grey">${esc(programLabel(p.program, p.programName))} &middot; ${esc(p.year)}</span>
     ${p.agenda ? `<span class="tag gold">${esc(String(p.agenda).split(',')[0])}</span>` : ''}
     ${p.restricted ? '<span class="tag red">Restricted</span>' : ''}`;
  setText('vAbstract', ' ' + (p.abstract || 'No abstract on file.'));
  const fileSelect = document.getElementById('vFileSelect');
  const files = p.files?.length ? p.files : [{ id: 0, name: p.fileName }];
  fileSelect.innerHTML = files.map((f, i) => `<option value="${esc(f.id)}">${esc(f.name)}${i === 0 ? ' (primary)' : ''}</option>`).join('');
  setText('vPages', [p.pages ? p.pages + ' pages' : null,
                     p.ocrStatus === 'done' ? 'Text indexed'
                     : p.ocrStatus === 'pending' ? 'OCR pending'
                     : p.ocrStatus === 'failed' ? 'OCR failed' : null]
                    .filter(Boolean).join(' \u00B7 ') || 'Manuscript on file');

  const btn = document.getElementById('vOpenBtn');
  if (p.canOpen) {
    btn.textContent = 'Open full text';
    btn.onclick = () => {
      const fileId = fileSelect.value;
      window.open('file.php?id=' + p.id + (fileId ? '&file_id=' + encodeURIComponent(fileId) : ''), '_blank');
    };
  } else {
    btn.textContent = 'Request to view';
    btn.onclick = () => { closeModals(); openRequest(p.id); };
  }

  openModal('viewerModal');
}

/* ------------------ VIEW REQUESTS ------------------ */
function openRequest(id) {
  const p = LAST_RESULTS.find(x => x.id === id);
  document.getElementById('rqId').value = id;
  setText('rqTitle', p ? p.title : '');
  document.getElementById('rqPurpose').value = '';
  openModal('requestModal');
}
async function sendRequest() {
  const purpose = document.getElementById('rqPurpose').value.trim();
  if (!purpose) { toast('State your purpose first', 'err'); return; }
  const d = await API.post('requests.php', {
    research_id: +document.getElementById('rqId').value, purpose,
  });
  if (d.ok) closeModals();
  toast(d.msg, d.ok ? undefined : 'err');
}

async function loadRequests() {
  const d  = await API.get('requests.php');
  const tb = document.getElementById('requestsBody');
  if (!d.ok) { if (tb) tb.innerHTML = rowMsg(5, d.msg || 'Not available'); return; }

  if (tb) tb.innerHTML = d.results.length ? d.results.map(r => {
    const cell = r.decided
      ? `<span class="tag ${r.decided === 'Accepted' ? '' : 'red'}">${esc(r.decided)}</span>`
      : `<div class="req-actions">
           <button class="btn btn-primary btn-sm" onclick="decide(${r.id},'accepted')">Accept</button>
           <button class="btn btn-ghost btn-sm"   onclick="decide(${r.id},'rejected')">Reject</button></div>`;
    return `<tr><td>${esc(r.who)}</td><td>${esc(r.what)}</td><td>${esc(r.why)}</td>
      <td style="white-space:nowrap;color:var(--faint)">${esc(r.when)}</td><td>${cell}</td></tr>`;
  }).join('') : rowMsg(5, 'No view requests yet.');

  const badge = document.getElementById('reqBadge');
  if (badge) {
    const n = d.results.filter(r => !r.decided).length;
    badge.textContent = n;
    badge.style.display = n ? 'grid' : 'none';
  }
}
async function decide(id, decision) {
  const d = await API.post('requests.php', { request_id: id, decision });
  toast(d.msg, d.ok && d.emailSent !== false ? undefined : 'err');
  loadRequests();
}

/* ------------------ MANAGE OUTPUTS ------------------ */
let outputsTimer;
function debouncedOutputs() { clearTimeout(outputsTimer); outputsTimer = setTimeout(renderOutputs, 300); }

async function renderOutputs() {
  const tb = document.getElementById('outputsBody');
  if (!tb) return;
  const d = await API.get('outputs.php', { q: document.getElementById('outputsFilter').value.trim() });
  if (!d.ok) { tb.innerHTML = rowMsg(4, d.msg || 'Not available'); return; }
  OUTPUT_CACHE = d.results;

  setText('outputsSub', [
    d.canUpdate && 'Update details',
    d.canRestrict && 'Manage access',
    d.canArchive && 'Archive records',
    d.canRestore && 'Restore archived records',
  ].filter(Boolean).join(' · '));

  tb.innerHTML = d.results.length ? d.results.map(o => {
    const access = o.archived   ? '<span class="tag grey">Archived</span>'
                 : o.restricted ? '<span class="tag red">Restricted</span>'
                 : '<span class="tag">Public</span>';
    const actions = [];
    if (o.archived) {
      if (d.canRestore)
        actions.push(`<button class="btn btn-ghost btn-sm" onclick="outputAction(${o.id},'restore')">Restore</button>`);
    } else {
      if (d.canUpdate)
        actions.push(`<button class="btn btn-ghost btn-sm" onclick="openEdit(${o.id})">Update info</button>`);
      if (d.canRestrict)
        actions.push(`<button class="btn btn-ghost btn-sm" onclick="outputAction(${o.id},'${o.restricted ? 'unrestrict' : 'restrict'}')">${o.restricted ? 'Unrestrict' : 'Restrict'}</button>`);
      if (d.canArchive)
        actions.push(`<button class="btn btn-ghost btn-sm" onclick="confirmArchive(${o.id})">Archive</button>`);
    }
    return `<tr style="${o.archived ? 'opacity:.5' : ''}">
      <td>${esc(o.title)}</td>
      <td>${esc(programLabel(o.program, o.programName))} &middot; ${esc(o.year)}</td>
      <td>${access}</td><td style="white-space:nowrap">${actions.join(' ') || '&mdash;'}</td></tr>`;
  }).join('') : rowMsg(4, 'No research outputs to manage yet.');
}

async function outputAction(id, action) {
  const d = await API.post('outputs.php', { action, id });
  toast(d.msg, d.ok ? undefined : 'err');
  renderOutputs();
}
function confirmArchive(id) {
  const o = OUTPUT_CACHE.find(x => x.id === id);
  openConfirm('Archive this research output?',
    `\u201C${o ? o.title : 'This output'}\u201D will be hidden from search results.`,
    async () => { closeModals(); await outputAction(id, 'archive'); });
}

async function openEdit(id) {
  const d = await API.get('viewer.php', { id });
  if (!d.ok) { toast(d.msg, 'err'); return; }
  const p = d.result;
  document.getElementById('edId').value       = p.id;
  document.getElementById('edTitle').value    = p.title;
  document.getElementById('edAuthors').value  = p.authors || '';
  document.getElementById('edYear').value     = p.year;
  document.getElementById('edKeywords').value = p.keywords || '';
  document.getElementById('edAbstract').value = p.abstract || '';
  document.getElementById('edProgram').value  = p.progId;

  EDIT_AGENDA = new Set(p.agendaIds || []);
  renderAgendaChips();
  openModal('editModal');
}
function renderAgendaChips() {
  document.getElementById('edAgendaChips').innerHTML = LOOKUPS.agenda.map(a =>
    `<button type="button" class="chip${EDIT_AGENDA.has(a.id) ? ' on' : ''}"
       onclick="toggleAgendaChip(${a.id})">${esc(a.name)}</button>`).join('');
}
function toggleAgendaChip(id) {
  EDIT_AGENDA.has(id) ? EDIT_AGENDA.delete(id) : EDIT_AGENDA.add(id);
  renderAgendaChips();
}
async function saveOutput() {
  const d = await API.post('outputs.php', {
    action:     'update',
    id:         +document.getElementById('edId').value,
    title:      document.getElementById('edTitle').value.trim(),
    authors:    document.getElementById('edAuthors').value.trim(),
    year:       +document.getElementById('edYear').value,
    prog_id:    +document.getElementById('edProgram').value,
    keywords:   document.getElementById('edKeywords').value.trim(),
    abstract:   document.getElementById('edAbstract').value.trim(),
    agenda_ids: [...EDIT_AGENDA],
  });
  if (d.ok) closeModals();
  toast(d.msg, d.ok ? undefined : 'err');
  renderOutputs();
}

/* ------------------ RESEARCH AGENDA ------------------ */
async function renderAgenda() {
  const tb = document.getElementById('agendaBody');
  if (!tb) return;
  const d = await API.get('agenda.php');
  if (!d.ok) { tb.innerHTML = rowMsg(7, d.msg || 'Not available'); return; }
  AGENDA_CACHE = d.results;

  document.getElementById('newAgendaBtn').style.display = d.editable ? 'inline-flex' : 'none';
  document.getElementById('agendaArchiveFilterWrap').style.display = d.canArchive ? 'block' : 'none';
  setText('agendaSub', d.editable
    ? 'Submit or update agenda tags. Changes must be approved by CRP before they can be used.'
    : d.canReview
      ? 'Review agenda tags submitted by program heads. Approve them for use or deny them for revision.'
      : 'Institutional research priorities (view only for your role)');

  const filter = document.getElementById('agendaArchiveFilter').value;
  const displayed = d.results.filter(t => {
    if (filter === 'eligible') return t.active && t.archiveEligible;
    if (filter === 'archived') return !t.active;
    return true;
  });
  tb.innerHTML = displayed.length ? displayed.map(t => {
    const actions = [
      t.approvalStatus === 'pending' && d.canReview
        ? `<button class="btn btn-primary btn-sm" onclick="confirmAgendaReview('approve',${t.id})">Approve</button>
           <button class="btn btn-danger btn-sm" onclick="confirmAgendaReview('deny',${t.id})">Deny</button>`
        : '',
      t.active && d.editable
        ? `<button class="btn btn-ghost btn-sm" onclick="openAgendaModal(${t.id})">Update</button>`
        : '',
      t.active && d.canArchive && t.archiveEligible
        ? `<button class="btn btn-ghost btn-sm" onclick="confirmAgendaArchive(${t.id})">Archive</button>`
        : '',
      !t.active && d.canArchive
        ? `<button class="btn btn-ghost btn-sm" onclick="agendaAction('restore',${t.id})">Restore</button>`
        : '',
      t.active && d.canArchive && !t.archiveEligible
        ? '<span class="hint">Archive available after 10 years</span>'
        : '',
    ].filter(Boolean).join(' ');
    const created = t.createdAt
      ? new Date(t.createdAt).toLocaleDateString()
      : 'Unknown';
    const statusLabel = !t.active ? 'Archived'
      : t.approvalStatus === 'pending' ? 'Pending CRP approval'
      : t.approvalStatus === 'denied' ? 'Denied'
      : 'Approved';
    const statusClass = !t.active ? 'grey'
      : t.approvalStatus === 'pending' ? 'gold'
      : t.approvalStatus === 'denied' ? 'red' : '';
    return `<tr style="${t.active ? '' : 'opacity:.55'}">
      <td><span class="tag ${statusClass}">${esc(t.name)}</span></td>
      <td style="color:var(--muted)">${esc(t.desc)}</td><td>${esc(t.submittedBy || '—')}</td>
      <td>${t.count}</td><td>${esc(created)}</td>
      <td><span class="tag ${statusClass}">${statusLabel}</span></td>
      <td class="ag-actions" style="white-space:nowrap">${actions || '&mdash;'}</td></tr>`;
  }).join('') : rowMsg(7, filter === 'eligible'
    ? 'No research agendas older than 10 years are eligible to archive.'
    : filter === 'archived' ? 'No archived research agendas.' : 'No research agendas have been created yet.');
}
function openAgendaModal(id) {
  const t = id ? AGENDA_CACHE.find(x => x.id === id) : null;
  setText('agendaModalTitle', t ? 'Update research agenda tag' : 'New research agenda tag');
  document.getElementById('agId').value   = t ? t.id : '';
  document.getElementById('agName').value = t ? t.name : '';
  document.getElementById('agDesc').value = t ? t.desc : '';
  openModal('agendaModal');
}
async function saveAgenda() {
  const id = document.getElementById('agId').value;
  const name = document.getElementById('agName').value.trim();
  if (!name) {
    toast('Enter a research agenda title', 'err');
    document.getElementById('agName').focus();
    return;
  }
  const d  = await API.post('agenda.php', {
    action: id ? 'update' : 'create',
    id: id ? +id : undefined,
    name,
    desc: document.getElementById('agDesc').value.trim(),
  });
  if (d.ok) { closeModals(); loadLookups(); }
  toast(d.msg, d.ok ? undefined : 'err');
  renderAgenda();
}
async function agendaAction(action, id) {
  const d = await API.post('agenda.php', { action, id });
  toast(d.msg, d.ok ? undefined : 'err');
  renderAgenda(); loadLookups();
}
function confirmAgendaArchive(id) {
  const t = AGENDA_CACHE.find(x => x.id === id);
  openConfirm('Archive this research agenda tag?',
    `\u201C${t ? t.name : 'This tag'}\u201D will no longer be selectable for new uploads. Works already tagged keep it.`,
    async () => { closeModals(); await agendaAction('archive', id); });
}
function confirmAgendaReview(action, id) {
  const tag = AGENDA_CACHE.find(x => x.id === id);
  if (!tag || !['approve', 'deny'].includes(action)) return;
  const approving = action === 'approve';
  openConfirm(`${approving ? 'Approve' : 'Deny'} “${tag.name}”?`,
    approving
      ? 'This agenda tag will become available for new research outputs.'
      : 'This agenda tag will remain unavailable. The program head can update and resubmit it; if it is not resubmitted, the denied tag is discarded after 24 hours.',
    async () => { closeModals(); await agendaAction(action, id); },
    approving ? 'Approve agenda' : 'Deny agenda');
}

/* ------------------ ACCOUNTS ------------------ */
let ACCOUNTS_CACHE = [];
let ACCOUNT_PERMISSIONS = {};
const ROLE_LABELS = {
  librarian: 'Admin', program_head: 'Program Head',
  crp: 'CRP',
  class_adviser: 'Class Adviser', technical_adviser: 'Technical Adviser',
};

async function loadAccounts() {
  const tb = document.getElementById('accountsBody');
  if (!tb) return;
  const d = await API.get('accounts.php');
  if (!d.ok) { tb.innerHTML = rowMsg(4, d.msg || 'Not available'); return; }

  document.getElementById('newAccountBtn').style.display = d.canCreate ? 'inline-flex' : 'none';
  document.getElementById('singleStudentBtn').style.display = d.canImport ? 'inline-flex' : 'none';
  document.getElementById('classListBtn').style.display  = d.canImport ? 'inline-flex' : 'none';
  document.getElementById('facultyStatusBtn').style.display = d.canFacultyStatus ? 'inline-flex' : 'none';
  ACCOUNTS_CACHE = d.results;
  ACCOUNT_PERMISSIONS = d;
  if (d.isProgramHead) {
    const program = LOOKUPS.programs.find(p => Number(p.id) === Number(d.programId));
    setText('accountsTitle', 'Faculty & advisers');
    setText('accountsSub', program
      ? `Manage faculty and adviser accounts for ${program.code} — ${program.name}`
      : 'Your account does not have a program assigned.');
  }
  const programFilter = document.getElementById('accountProgramFilter');
  const programSelect = document.getElementById('accountProgramSelect');
  programFilter.style.display = d.canFilterProgram ? 'block' : 'none';
  if (d.canFilterProgram) {
    const selected = programSelect.value;
    programSelect.innerHTML = '<option value="">All programs</option>' +
      groupedProgramOptions(LOOKUPS.programs, 'id') +
      '<option value="__none__">No program / University-wide</option>';
    programSelect.value = selected;
  }
  renderAccounts();
}

function renderAccounts() {
  const tb = document.getElementById('accountsBody');
  if (!tb) return;
  const d = ACCOUNT_PERMISSIONS;
  const selectedProgram = document.getElementById('accountProgramSelect')?.value || '';
  const results = selectedProgram
    ? ACCOUNTS_CACHE.filter(u => selectedProgram === '__none__'
        ? u.programId === null
        : String(u.programId) === selectedProgram)
    : ACCOUNTS_CACHE;

  tb.innerHTML = results.length ? results.map(u => {
    const isStudent = u.baseRole === 'student';
    const status = (d.canToggle && isStudent)
      ? `<label class="switch"><input type="checkbox" ${u.active ? 'checked' : ''}
           onchange="toggleAccount(${u.id}, this.checked)"><span class="slider"></span></label>`
      : `<span class="tag ${u.accountStatus === 'active' ? '' : 'grey'}">${esc((u.accountStatus || (u.active ? 'active' : 'inactive')).replace(/_/g, ' '))}</span>`;

    let actions = '';
    if (d.canStatus && isStudent && u.studentStatus) {
      const opts = ['enrolled', 'graduated', 'on_leave', 'dropped'].map(s =>
        `<option value="${s}" ${u.studentStatus === s ? 'selected' : ''}>${s.replace('_', ' ')}</option>`).join('');
      actions += `<select style="padding:6px 8px;border:1px solid var(--line);border-radius:7px;background:#fff;font-size:13px"
                    onchange="setStudentStatus(${u.id}, this.value)">${opts}</select> `;
    }
    if (!isStudent && !u.isSelf) {
      (u.manageableRoleKeys || []).forEach(rk => {
        const has = u.roleKeys.includes(rk);
        actions += `<button class="btn btn-ghost btn-sm"
          onclick="roleAction(${u.id},'${rk}','${has ? 'revoke' : 'grant'}')">
          ${has ? 'Revoke' : 'Grant'} ${ROLE_LABELS[rk]}</button> `;
      });
    }
    if (u.canResetPassword) {
      actions += `<button class="btn btn-ghost btn-sm" onclick="resetAccountPassword(${u.id})">Reset password</button> `;
    }
    if (d.canDeleteAccount && !u.isSelf) {
      actions += `<button class="btn btn-danger btn-sm" onclick="deleteAccount(${u.id})">Delete account</button> `;
    }

    return `<tr><td>${esc(u.name)}<div style="font-size:12px;color:var(--faint)">${esc(u.email)}</div></td>
      <td>${esc(u.roles)}</td><td>${status}</td>
      <td><div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">${actions || '&mdash;'}</div></td></tr>`;
  }).join('') : rowMsg(4, selectedProgram
    ? 'No accounts found for this program.'
    : 'No accounts to manage yet.');
}

function openFacultyStatusFlow() {
  document.getElementById('facultyStatus').value = '';
  document.getElementById('facultyCandidatesField').style.display = 'none';
  document.getElementById('facultyStatusMember').innerHTML = '';
  document.getElementById('facultyStatusConfirmBtn').disabled = true;
  openModal('facultyStatusModal');
}

function showFacultyStatusCandidates() {
  const status = document.getElementById('facultyStatus').value;
  const field = document.getElementById('facultyCandidatesField');
  const memberSelect = document.getElementById('facultyStatusMember');
  const label = document.getElementById('facultyCandidatesLabel');
  const hint = document.getElementById('facultyCandidatesHint');
  const confirm = document.getElementById('facultyStatusConfirmBtn');
  confirm.disabled = true;
  memberSelect.innerHTML = '';
  if (!status) {
    field.style.display = 'none';
    return;
  }

  const eligibleStatuses = status === 'active' ? ['inactive', 'retired'] : ['active'];
  const eligible = ACCOUNTS_CACHE.filter(u =>
    u.isFaculty && eligibleStatuses.includes(u.accountStatus)
  );
  const unique = [...new Map(eligible.map(u => [u.id, u])).values()];
  label.textContent = status === 'active'
    ? 'Select an inactive or retired faculty member'
    : 'Select an active faculty member';
  memberSelect.innerHTML = '<option value="">Select a faculty member</option>' +
    unique.map(u => `<option value="${u.id}">${esc(u.name)} (${esc(u.accountStatus)})</option>`).join('');
  hint.textContent = unique.length
    ? `${unique.length} eligible faculty member${unique.length === 1 ? '' : 's'} found.`
    : 'No faculty members are currently eligible for this status.';
  field.style.display = 'block';
}

function updateFacultyStatusConfirm() {
  document.getElementById('facultyStatusConfirmBtn').disabled =
    !document.getElementById('facultyStatusMember').value;
}

async function confirmFacultyStatus() {
  const userId = Number(document.getElementById('facultyStatusMember').value);
  const status = document.getElementById('facultyStatus').value;
  if (!userId || !status) return;
  const d = await API.post('accounts.php', { action: 'set_status', user_id: userId, status });
  toast(d.msg, d.ok && d.emailSent !== false ? undefined : 'err');
  if (d.ok) {
    closeModals();
  }
  await loadAccounts();
  if (!d.ok) showFacultyStatusCandidates();
}

function roleAction(userId, roleKey, action) {
  const lbl = ROLE_LABELS[roleKey] || roleKey;
  const go = async () => {
    closeModals();
    const d = await API.post('accounts.php', { action, user_id: userId, role_key: roleKey });
    toast(d.msg, d.ok && d.emailSent !== false ? undefined : 'err');
    loadAccounts();
  };
  if (action === 'revoke')
    openConfirm(`Revoke ${lbl}?`,
      'This user immediately loses the permissions of that role. It can be granted again anytime.', go);
  else go();
}
async function toggleAccount(userId, active) {
  const d = await API.post('accounts.php', { action: 'toggle', user_id: userId, active });
  toast(d.msg, d.ok && d.emailSent !== false ? undefined : 'err');
}
async function setStudentStatus(userId, status) {
  const d = await API.post('accounts.php', { action: 'set_status', user_id: userId, status });
  toast(d.msg, d.ok && d.emailSent !== false ? undefined : 'err');
}
async function createAccount() {
  const emailInput = document.getElementById('acEmail');
  const localOrFullEmail = emailInput.value.trim();
  const email = localOrFullEmail.endsWith('@')
    ? `${localOrFullEmail}hnu.edu.ph`
    : (localOrFullEmail.includes('@') ? localOrFullEmail : `${localOrFullEmail}@hnu.edu.ph`);
  if (!email.toLowerCase().endsWith('@hnu.edu.ph')) {
    toast('Use an institutional email ending in @hnu.edu.ph', 'err');
    emailInput.focus();
    return;
  }
  const d = await API.post('accounts.php', {
    action:    'create_faculty',
    fac_id_no: document.getElementById('acIdNo').value.trim(),
    first_name:      document.getElementById('acFirstName').value.trim(),
    middle_initial: document.getElementById('acMiddleInitial').value.trim(),
    last_name:       document.getElementById('acLastName').value.trim(),
    email,
    prog_id:   +document.getElementById('acProgram').value,
  });
  if (d.ok) {
    if (d.emailSent) {
      closeModals();
      toast(d.msg);
    } else {
      document.getElementById('accountCreateResult').style.display = 'block';
      setText('accountCreateMessage', d.msg);
      setText('accountTempPassword', d.temp_password);
      toast(d.msg, 'err');
    }
    loadAccounts();
  } else toast(d.msg, 'err');
}
function resetAccountPassword(userId) {
  const user = ACCOUNTS_CACHE.find(account => account.id === userId);
  if (!user) return;
  openConfirm(`Reset ${user.name}'s password?`,
    'A new temporary password will replace the current one. The user must change it at the next sign-in. The temporary password will be shown once and emailed if delivery is available.',
    async () => {
      closeModals();
      const d = await API.post('accounts.php', { action: 'reset_password', user_id: userId });
      if (!d.ok) { toast(d.msg, 'err'); return; }
      setText('resetPasswordMessage', d.emailSent
        ? 'The temporary password was also emailed to the account holder.'
        : 'Email delivery failed. Give this temporary password to the account holder securely.');
      document.getElementById('resetPasswordValue').value = d.temp_password || '';
      openModal('resetPasswordModal');
      await loadAccounts();
    });
}

function deleteAccount(userId) {
  const user = ACCOUNTS_CACHE.find(account => account.id === userId);
  if (!user) return;
  openConfirm(`Are you sure you want to permanently delete ${user.name}'s account?`,
    'This cannot be undone. The sign-in account will be removed, while audit history is retained without the account link. Accounts still tied to research, advising, or request records cannot be deleted until those records are reassigned.',
    async () => {
      closeModals();
      const d = await API.post('accounts.php', { action: 'delete', user_id: userId });
      toast(d.msg, d.ok ? undefined : 'err');
      if (d.ok) await loadAccounts();
    }, 'Permanently delete');
}
async function copyResetPassword() {
  const input = document.getElementById('resetPasswordValue');
  if (!input || !input.value) return;
  let copied = false;
  try {
    await navigator.clipboard.writeText(input.value);
    copied = true;
  } catch (_) {
    input.focus();
    input.select();
    copied = document.execCommand('copy');
  }
  toast(copied ? 'Temporary password copied' : 'Select the password and copy it manually', copied ? undefined : 'err');
}
function openAccountModal() {
  ['acIdNo', 'acFirstName', 'acMiddleInitial', 'acLastName', 'acEmail'].forEach(id => {
    document.getElementById(id).value = '';
  });
  document.getElementById('accountCreateResult').style.display = 'none';
  setText('accountCreateMessage', '');
  setText('accountTempPassword', '');
  openModal('accountModal');
}
function openSingleStudentModal() {
  ['singleStudentId', 'singleStudentName', 'singleStudentEmail'].forEach(id => {
    document.getElementById(id).value = '';
  });
  document.getElementById('singleStudentSection').value = '';
  ['singleStudentSubject', 'singleStudentSectionCode'].forEach(id => {
    const field = document.getElementById(id);
    if (field) field.value = '';
  });
  document.getElementById('singleStudentResult').style.display = 'none';
  setText('singleStudentMessage', '');
  setText('singleStudentTempPassword', '');
  openModal('singleStudentModal');
}

function clearTypedSection(prefix) {
  const subject = document.getElementById(`${prefix}Subject`);
  const sectionCode = document.getElementById(`${prefix}SectionCode`);
  if (subject) subject.value = '';
  if (sectionCode) sectionCode.value = '';
}

function clearExistingSection(prefix) {
  const selectId = prefix === 'cl' ? 'clSection' : 'singleStudentSection';
  const select = document.getElementById(selectId);
  if (select) select.value = '';
}

async function createSingleStudent() {
  const sectionId = document.getElementById('singleStudentSection').value;
  const subjectName = document.getElementById('singleStudentSubject')?.value.trim() || '';
  const sectionCode = document.getElementById('singleStudentSectionCode')?.value.trim() || '';
  const studentId = document.getElementById('singleStudentId').value.trim();
  const name = document.getElementById('singleStudentName').value.trim();
  const email = document.getElementById('singleStudentEmail').value.trim();
  const hasTypedSection = Boolean(subjectName || sectionCode);
  if ((!sectionId && !(subjectName && sectionCode)) || (sectionId && hasTypedSection)
      || !studentId || !name || !email) {
    toast('Enter the student details and choose an existing section or provide both subject and section letter.', 'err');
    return;
  }

  const payload = {
    student_id: studentId,
    name,
    email,
  };
  if (sectionId) payload.section_id = Number(sectionId);
  else {
    payload.subject_name = subjectName;
    payload.section_code = sectionCode;
  }
  const d = await API.post('student.php', payload);
  if (!d.ok) { toast(d.msg || 'Could not create the student account.', 'err'); return; }
  await loadLookups();

  if (d.emailSent) {
    closeModals();
    toast(d.msg);
  } else {
    document.getElementById('singleStudentResult').style.display = 'block';
    setText('singleStudentMessage', d.msg);
    setText('singleStudentTempPassword', d.temp_password);
    toast(d.msg, 'err');
  }
  await loadAccounts();
}

async function uploadClassList() {
  const file  = document.getElementById('clFile').files[0];
  const secId = document.getElementById('clSection').value;
  const subjectName = document.getElementById('clSubject')?.value.trim() || '';
  const sectionCode = document.getElementById('clSectionCode')?.value.trim() || '';
  const hasTypedSection = Boolean(subjectName || sectionCode);
  if (!file)  { toast('Choose a CSV file first', 'err'); return; }
  if ((!secId && !(subjectName && sectionCode)) || (secId && hasTypedSection)) {
    toast('Choose an existing section or provide both subject and section letter.', 'err');
    return;
  }
  const fd = new FormData();
  fd.append('csv', file);
  if (secId) fd.append('sec_id', secId);
  else {
    fd.append('subject_name', subjectName);
    fd.append('section_code', sectionCode);
  }
  const d = await API.form('class_list.php', fd);
  if (d.ok) closeModals();
  if (d.ok) await loadLookups();
  toast(d.msg, d.ok && !d.emailFailures ? undefined : 'err');
  if (d.errors && d.errors.length) console.warn('Class list issues:', d.errors);
  loadAccounts();
}

/* ------------------ UPLOAD ------------------ */
let UPLOAD_FILES_SELECTED = [];
function chooseUploadFiles(kind) {
  document.getElementById(kind === 'digital' ? 'upDigitalFiles' : 'upScannedFiles').click();
}
function addUploadFiles(files, kind) {
  const allowed = kind === 'digital' ? ['pdf', 'docx'] : ['pdf', 'jpg', 'jpeg', 'png'];
  const accepted = files.filter(file => allowed.includes(file.name.split('.').pop().toLowerCase()));
  if (accepted.length !== files.length) {
    toast(kind === 'digital' ? 'Choose PDF or DOCX files in this upload path.' : 'Choose PDF, JPG, or PNG files in this upload path.', 'err');
  }
  if (!accepted.length) return;
  const seen = new Set(UPLOAD_FILES_SELECTED.map(file => `${file.name}:${file.size}:${file.lastModified}`));
  for (const file of accepted) {
    const key = `${file.name}:${file.size}:${file.lastModified}`;
    if (!seen.has(key)) { UPLOAD_FILES_SELECTED.push(file); seen.add(key); }
  }
  const totalKb = Math.round(UPLOAD_FILES_SELECTED.reduce((sum, file) => sum + file.size, 0) / 1024);
  setText('uploadZoneTxt', `${UPLOAD_FILES_SELECTED.length} file${UPLOAD_FILES_SELECTED.length === 1 ? '' : 's'} selected \u2713 (${totalKb} KB total): ${UPLOAD_FILES_SELECTED.map(f => f.name).join(', ')}`);
  document.getElementById('uploadSelection').style.display = 'flex';
}
function fileChosen(kind) {
  const input = document.getElementById(kind === 'digital' ? 'upDigitalFiles' : 'upScannedFiles');
  const files = [...input.files];
  if (!files.length) return;
  addUploadFiles(files, kind);
  input.value = '';
}
function clearUploadFiles() {
  UPLOAD_FILES_SELECTED = [];
  document.getElementById('upDigitalFiles').value = '';
  document.getElementById('upScannedFiles').value = '';
  document.getElementById('uploadSelection').style.display = 'none';
  setText('uploadZoneTxt', '');
}
function fileDropped(event, kind) {
  const files = [...(event.dataTransfer?.files || [])];
  if (!files.length) return;
  addUploadFiles(files, kind);
}
function addUploadKeyword(value) {
  const input = document.getElementById('upKeywordInput');
  const keyword = String(value ?? input?.value ?? '').trim();
  if (!keyword) return;
  if (keyword.includes(',')) { toast('Add one keyword tag at a time; commas are not allowed.', 'err'); return; }
  if (keyword.length > 50) { toast('Keyword tags can be up to 50 characters.', 'err'); return; }
  if (!UPLOAD_KEYWORDS_SELECTED.some(tag => tag.toLocaleLowerCase() === keyword.toLocaleLowerCase())) {
    UPLOAD_KEYWORDS_SELECTED.push(keyword);
  }
  if (input) input.value = '';
  renderUploadKeywords();
}
function removeUploadKeyword(index) {
  UPLOAD_KEYWORDS_SELECTED.splice(index, 1);
  renderUploadKeywords();
}
function renderUploadKeywords() {
  const chips = document.getElementById('upKeywordChips');
  if (!chips) return;
  chips.innerHTML = UPLOAD_KEYWORDS_SELECTED.map((tag, i) =>
    `<span class="keyword-chip">${esc(tag)}<button type="button" aria-label="Remove ${esc(tag)}" onclick="removeUploadKeyword(${i})">&times;</button></span>`
  ).join('');
  const popular = (LOOKUPS.popularKeywords || []).filter(k =>
    !UPLOAD_KEYWORDS_SELECTED.some(tag => tag.toLocaleLowerCase() === String(k.name).toLocaleLowerCase())
  );
  const popularEl = document.getElementById('upPopularKeywords');
  if (popularEl) popularEl.innerHTML = popular.length ? popular.map(k =>
    `<button type="button" class="popular-keyword" data-keyword="${esc(k.name)}" onclick="addUploadKeyword(this.dataset.keyword)">${esc(k.name)} <small>${k.uses}</small></button>`
  ).join('') : '<span class="hint">No popular tags yet.</span>';
  const hidden = document.getElementById('upKeywords');
  if (hidden) hidden.value = UPLOAD_KEYWORDS_SELECTED.join(', ');
}
function renderUploadAuthorOptions() {
  const options = document.getElementById('upAuthorOptions');
  if (!options) return;
  const users = LOOKUPS.authors || [];
  const query = (document.getElementById('upAuthorSearch')?.value || '').trim().toLocaleLowerCase();
  const selected = new Set(UPLOAD_AUTHORS_SELECTED.map(a => String(a.id)));
  const matches = users.filter(a => !selected.has(String(a.id)) &&
    `${a.name} ${a.id} ${a.program || ''} ${a.type || ''}`.toLocaleLowerCase().includes(query)).slice(0, 30);
  options.innerHTML = matches.length ? matches.map(a =>
    `<button type="button" role="option" class="upload-author-option" onclick="addUploadAuthor('${esc(a.id)}')"><span>${esc(a.name)} <small>(${esc(a.type || 'User')})</small></span><small>ID ${esc(a.id)}${a.program ? ` · ${esc(a.program)}` : ''}</small></button>`
  ).join('') : '<div class="hint">No matching users</div>';
  const selectedEl = document.getElementById('upSelectedAuthors');
  if (selectedEl) selectedEl.innerHTML = UPLOAD_AUTHORS_SELECTED.map((a, i) =>
    `<span class="upload-author-chip">${i + 1}. ${esc(a.name)} <button type="button" aria-label="Remove ${esc(a.name)}" onclick="removeUploadAuthor('${esc(a.id)}')">&times;</button></span>`
  ).join('');
}
function addUploadAuthor(id) {
  const author = (LOOKUPS.authors || []).find(a => String(a.id) === String(id));
  if (author && !UPLOAD_AUTHORS_SELECTED.some(a => String(a.id) === String(id))) UPLOAD_AUTHORS_SELECTED.push(author);
  renderUploadAuthorOptions();
}
function removeUploadAuthor(id) {
  UPLOAD_AUTHORS_SELECTED = UPLOAD_AUTHORS_SELECTED.filter(a => String(a.id) !== String(id));
  renderUploadAuthorOptions();
}
async function submitUpload() {
  const files = UPLOAD_FILES_SELECTED;
  const title = document.getElementById('upTitle').value.trim();
  const programId = document.getElementById('upProgram').value;
  const missing = [];
  if (!files.length) missing.push('add at least one file');
  if (!title) missing.push('enter a research title');
  if (!programId) missing.push('choose a program');
  if (missing.length) {
    const details = missing.length === 1 ? missing[0] : `${missing.slice(0, -1).join(', ')} and ${missing.at(-1)}`;
    toast(`Before uploading, please ${details}.`, 'err');
    if (!programId) document.getElementById('upProgram').focus();
    else if (!title) document.getElementById('upTitle').focus();
    return;
  }
  const totalBytes = files.reduce((sum, file) => sum + file.size, 0);
  if (totalBytes > 128 * 1024 * 1024) { toast('The selected files exceed the 128 MB total upload limit', 'err'); return; }

  const btn = document.getElementById('upBtn');
  btn.disabled = true; btn.textContent = 'Uploading\u2026';

  const fd = new FormData();
  files.forEach(file => fd.append('files[]', file));
  fd.append('title', title);
  UPLOAD_AUTHORS_SELECTED.forEach(author => fd.append('author_user_ids[]', author.id));
  fd.append('prog_id',       programId);
  fd.append('year',          document.getElementById('upYear').value);
  fd.append('access_status', document.getElementById('upAccess').value);
  fd.append('abstract',      document.getElementById('upAbstract').value.trim());
  fd.append('keywords',      UPLOAD_KEYWORDS_SELECTED.join(', '));
  fd.append('agenda_ids[]',  document.getElementById('upAgenda').value);

  const d = await API.form('upload.php', fd);
  btn.disabled = false; btn.textContent = 'Upload to archive';
  toast(d.msg, d.ok ? undefined : 'err');

  if (d.ok) {
    const qrBox = document.getElementById('uploadQrBox');
    const qrImg = document.getElementById('uploadQrImg');
    const qrError = document.getElementById('uploadQrError');
    try {
      qrImg.src = plainTextQrDataUrl(
        title,
        document.getElementById('upAbstract').value,
        5,
        3
      );
      qrImg.style.display = 'block';
      qrBox.style.display = 'flex';
      qrError.style.display = 'none';
      qrError.textContent = '';
      document.getElementById('uploadQrTitle').textContent = 'Offline text QR code';
    } catch (error) {
      qrImg.src = '';
      qrImg.style.display = 'none';
      qrBox.style.display = 'flex';
      qrError.style.display = 'block';
      qrError.textContent = qrErrorMessage(error);
      document.getElementById('uploadQrTitle').textContent = 'QR code unavailable';
    }

    ['upTitle', 'upAuthorSearch', 'upAbstract', 'upKeywords'].forEach(id => document.getElementById(id).value = '');
    UPLOAD_AUTHORS_SELECTED = [];
    UPLOAD_AUTHORS_DEFAULTED = false;
    UPLOAD_KEYWORDS_SELECTED = [];
    renderUploadAuthorOptions();
    renderUploadKeywords();
    clearUploadFiles();
    loadLookups();
  }
}

/* ------------------ ACTIVITY LOGS ------------------ */
let LOG_WEEK_OFFSET = 0;
async function verifyAuditLogChain() {
  const status = document.getElementById('logIntegrityStatus');
  const button = document.querySelector('.log-integrity-actions button');
  if (!status) return;
  status.className = 'log-integrity-status';
  status.textContent = 'Verifying…';
  if (button) button.disabled = true;
  try {
    const d = await API.get('log_integrity.php');
    if (!d.ok) throw new Error(d.msg || 'Could not verify the audit log.');
    status.classList.add(d.valid ? 'valid' : 'invalid');
    status.textContent = d.valid
      ? `LogCrypt verified ${d.entries} entr${d.entries === 1 ? 'y' : 'ies'}`
      : `Integrity problem detected at log ${d.failedLogId || 'chain head'}`;
  } catch (error) {
    status.classList.add('invalid');
    status.textContent = error.message || 'Audit log verification failed.';
  } finally {
    if (button) button.disabled = false;
  }
}
async function renderLogs(filter, weekOffset = 0) {
  const el = document.getElementById('logsBody');
  if (!el) return;
  LOG_WEEK_OFFSET = weekOffset;
  el.innerHTML = '<p class="loading">Loading\u2026</p>';
  const d = await API.get('logs.php', {
    filter,
    q: document.getElementById('logSearch')?.value.trim() || '',
    from: document.getElementById('logFrom')?.value || '',
    to: document.getElementById('logTo')?.value || '',
    week_offset: weekOffset,
  });
  if (!d.ok) { el.innerHTML = `<p style="color:var(--muted)">${esc(d.msg || 'Not available')}</p>`; return; }
  const week = new Date(`${d.weekStart}T00:00:00`);
  const nextWeek = new Date(week); nextWeek.setDate(week.getDate() + 7);
  const today = new Date(); today.setHours(0, 0, 0, 0);
  const thisMonday = new Date(today); thisMonday.setDate(today.getDate() - ((today.getDay() + 6) % 7));
  const weekLabel = week.getTime() === thisMonday.getTime() ? 'This week'
    : `Week of ${week.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}`;
  const monthLabel = week.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
  const dateRange = `${week.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })} – ${new Date(nextWeek.getTime() - 86400000).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}`;
  el.innerHTML = `<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin:18px 0 8px">
      <button class="btn btn-ghost btn-sm" onclick="moveLogWeek(1)">‹ Previous week</button>
      <div style="text-align:center"><strong>${esc(monthLabel)}</strong><div class="hint">${esc(weekLabel)} · ${esc(dateRange)}</div></div>
      <button class="btn btn-ghost btn-sm" onclick="moveLogWeek(-1)" ${weekOffsetIsCurrent(weekOffset) ? 'disabled' : ''}>Next week ›</button>
    </div>` + (d.results.length ? d.results.map(l => `<div class="log-item"><span class="log-time">${esc(l.time)}</span>
     <span class="log-dot ${l.dot}"></span>
     <span><b>${esc(l.actor)}</b> ${esc(l.text)}</span></div>`).join('')
    : '<p style="color:var(--muted);font-size:13.5px">No activity recorded for this week with the current filters.</p>');
}
function moveLogWeek(direction) {
  const filter = document.querySelector('#logFilter button.on')?.dataset.f || 'all';
  renderLogs(filter, Math.max(0, LOG_WEEK_OFFSET + direction));
}
function weekOffsetIsCurrent(offset) { return offset <= 0; }
function filterLogs(btn) {
  document.querySelectorAll('#logFilter button').forEach(b => b.classList.remove('on'));
  btn.classList.add('on');
  renderLogs(btn.dataset.f);
}
function searchLogs() {
  const from = document.getElementById('logFrom').value;
  const to = document.getElementById('logTo').value;
  if (from && to && from > to) { toast('The start date must be before the end date', 'err'); return; }
  renderLogs(document.querySelector('#logFilter button.on')?.dataset.f || 'all', 0);
}
function clearLogSearch() {
  document.getElementById('logSearch').value = '';
  document.getElementById('logFrom').value = '';
  document.getElementById('logTo').value = '';
  searchLogs();
}

/* ------------------ SETTINGS ------------------ */
async function requestPasswordCode() {
  const btn = document.getElementById('pwRequestBtn');
  const resendBtn = document.getElementById('pwResendBtn');
  btn.disabled = true;
  if (resendBtn) resendBtn.disabled = true;
  let d;
  try {
    d = await API.post('password.php', {
      action:  'request_code',
      current: document.getElementById('pwCur').value,
      new:     document.getElementById('pwNew').value,
      confirm: document.getElementById('pwConf').value,
    });
  } finally {
    btn.disabled = false;
    if (resendBtn) resendBtn.disabled = false;
  }
  if (d.ok) {
    document.getElementById('pwCodeStep').style.display = 'block';
    document.getElementById('pwCode').focus();
  }
  toast(d.msg, d.ok ? undefined : 'err');
}

async function confirmPasswordCode() {
  const btn = document.getElementById('pwConfirmBtn');
  btn.disabled = true;
  let d;
  try {
    d = await API.post('password.php', {
      action: 'confirm_code',
      code: document.getElementById('pwCode').value.trim(),
    });
  } finally {
    btn.disabled = false;
  }
  if (d.ok) {
    ['pwCur', 'pwNew', 'pwConf', 'pwCode'].forEach(id => document.getElementById(id).value = '');
    document.getElementById('pwCodeStep').style.display = 'none';
    document.querySelector('.pw-banner')?.remove();
  }
  toast(d.msg, d.ok && d.emailSent !== false ? undefined : 'err');
}

/* ------------------ REPORT ------------------ */
function updateReportScopeFields() {
  const requestDates = document.getElementById('reportRequestDateFields');
  if (requestDates) requestDates.style.display = document.getElementById('rpScope').value === 'requests' ? 'grid' : 'none';
}

function resetReportFilters() {
  document.getElementById('rpScope').value = 'all';
  document.getElementById('rpCollege').value = '';
  populateFilteredProgramSelect('rpProgram', '', false);
  ['rpYearFrom', 'rpYearTo', 'rpUploadFrom', 'rpUploadTo', 'rpRequestFrom', 'rpRequestTo']
    .forEach(id => { document.getElementById(id).value = ''; });
  document.getElementById('rpAccess').value = '';
  document.getElementById('rpWorkStatus').value = 'all';
  updateReportScopeFields();
}

function runReport() {
  const scope = document.getElementById('rpScope').value;
  const yearFrom = document.getElementById('rpYearFrom').value;
  const yearTo = document.getElementById('rpYearTo').value;
  const uploadFrom = document.getElementById('rpUploadFrom').value;
  const uploadTo = document.getElementById('rpUploadTo').value;
  const requestFrom = document.getElementById('rpRequestFrom').value;
  const requestTo = document.getElementById('rpRequestTo').value;
  if (yearFrom && yearTo && Number(yearFrom) > Number(yearTo)) {
    toast('The starting year must not be after the ending year.', 'err'); return;
  }
  if (uploadFrom && uploadTo && uploadFrom > uploadTo) {
    toast('The upload start date must not be after the end date.', 'err'); return;
  }
  if (scope === 'requests' && requestFrom && requestTo && requestFrom > requestTo) {
    toast('The request start date must not be after the end date.', 'err'); return;
  }

  const params = new URLSearchParams();
  const values = {
    scope,
    college_id: document.getElementById('rpCollege').value,
    program_id: document.getElementById('rpProgram').value,
    year_from: yearFrom,
    year_to: yearTo,
    upload_from: uploadFrom,
    upload_to: uploadTo,
    access: document.getElementById('rpAccess').value,
    work_status: document.getElementById('rpWorkStatus').value,
    request_from: scope === 'requests' ? requestFrom : '',
    request_to: scope === 'requests' ? requestTo : '',
  };
  Object.entries(values).forEach(([key, value]) => { if (value !== '') params.set(key, value); });
  closeModals();
  location.href = `api/report.php?${params.toString()}`;
  toast('Report generated \u2014 downloading');
}

/* ------------------ SHARED UI ------------------ */
function setText(id, text) { const el = document.getElementById(id); if (el) el.textContent = text; }
function rowMsg(cols, msg) { return `<tr><td colspan="${cols}" style="color:var(--muted)">${esc(msg)}</td></tr>`; }
function emptyBox(title, sub) { return `<div class="empty"><b>${esc(title)}</b>${esc(sub)}</div>`; }

function toast(msg, type) {
  const t = document.getElementById('toast');
  if (!t || !msg) return;
  t.textContent = msg;
  t.className = 'toast show' + (type === 'err' ? ' err' : '');
  clearTimeout(t._h);
  t._h = setTimeout(() => t.classList.remove('show'), 3400);
}
function openModal(id) { const m = document.getElementById(id); if (m) m.classList.add('open'); }
function closeModals() {
  document.querySelectorAll('.modal-bg').forEach(m => m.classList.remove('open'));
  ['resetPasswordValue', 'singleStudentTempPassword'].forEach(id => {
    const secret = document.getElementById(id);
    if (!secret) return;
    if (id === 'singleStudentTempPassword') secret.textContent = '';
    else secret.value = '';
  });
}
function openConfirm(title, body, onYes, confirmLabel = 'Confirm') {
  setText('confirmTitle', title);
  setText('confirmBody', body);
  const button = document.getElementById('confirmBtn');
  button.textContent = confirmLabel;
  button.onclick = onYes;
  openModal('confirmModal');
}
function confirmSignOut() {
  openConfirm('Sign out?', 'Are you sure you want to sign out of SRAMS?', () => {
    closeModals();
    location.href = 'logout.php';
  }, 'Sign out');
}
function esc(s) {
  return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}
