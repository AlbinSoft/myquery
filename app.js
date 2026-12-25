import {
    html, render,
    signal, effect,
    useState, useEffect, useRef,
} from './preact.js';

// --- LOCAL STORAGE ------------------------------------------------------------

const LS = 'myquery:';
function lsGet(key, fallback = null) {
    try {
        const raw = localStorage.getItem(LS + key);
        return raw !== null ? JSON.parse(raw) : fallback;
    } catch { return fallback; }
}
function lsSet(key, value) {
    try { localStorage.setItem(LS + key, JSON.stringify(value)); } catch {}
}

// --- API ----------------------------------------------------------------------

// body: an object (sent as JSON) or a FormData (to upload files)
async function api(action, body = {}) {
    const isForm = body instanceof FormData;
    const res    = await fetch(`api.php?action=${action}`, {
        method:  'POST',
        headers: isForm ? {} : { 'Content-Type': 'application/json' },
        body:    isForm ? body : JSON.stringify(body),
    });
    let json;
    try { json = await res.json(); }
    catch { throw new Error(`Invalid response from the server (HTTP ${res.status})`); }
    if (!json.ok) {
        if (json.code === 'auth_required') authenticated.value = false;
        throw Object.assign(new Error(json.error ?? 'Unknown error'), { code: json.code });
    }
    return json.data;
}

// SQL travels base64-encoded (UTF-8 safe) so web application firewalls do not block it
function b64(text) {
    return bytesToB64(new TextEncoder().encode(text));
}

function bytesToB64(bytes) {
    let bin = '';
    for (let idx = 0; idx < bytes.length; idx += 0x8000) {
        bin += String.fromCharCode(...bytes.subarray(idx, idx + 0x8000));
    }
    return btoa(bin);
}

function bkt(name) {
    return '`' + String(name).replace(/`/g, '``') + '`';
}

function stop(fn) {
    return evt => { evt.stopPropagation(); fn(evt); };
}

function clamp(val, min, max) {
    return Math.max(min, Math.min(max, val));
}

// --- ICONS --------------------------------------------------------------------

const ICONS = {
    play:     'M6 4l14 8-14 8V4z',
    refresh:  'M21 4v6h-6 M3 20v-6h6 M5.5 9a7.5 7.5 0 0 1 12.4-2.6L21 10 M3 14l3.1 3.6A7.5 7.5 0 0 0 18.5 15',
    edit:     'M12 20h9 M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z',
    plus:     'M12 5v14 M5 12h14',
    code:     'M16 18l6-6-6-6 M8 6l-6 6 6 6',
    close:    'M18 6L6 18 M6 6l12 12',
    history:  'M12 21a9 9 0 1 0-9-9 M3 4v5h5 M12 7v5l3 2',
    download: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4 M7 10l5 5 5-5 M12 15V3',
    key:      'M15 7a4 4 0 1 1-4 4 M11 11l-8 8 M6 16l2 2 M9 13l2 2',
    lock:     'M5 11h14v10H5z M8 11V7a4 4 0 0 1 8 0v4',
    logout:   'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4 M16 17l5-5-5-5 M21 12H9',
    update:   'M12 3v12 M7 10l5 5 5-5 M5 21h14',
    tab:      'M3 7h18v13H3z M3 7l3-4h6l2 4',
    upload:   'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4 M17 8l-5-5-5 5 M12 3v12',
    server:   'M3 4h18v7H3z M3 13h18v7H3z M7 7.5h.01 M7 16.5h.01',
    copy:     'M9 9h12v12H9z M5 15H3V3h12v2',
};

function Icon({ name, size = 14, fill = false }) {
    return html`<svg class="icon" viewBox="0 0 24 24" width=${size} height=${size}
        fill=${fill ? 'currentColor' : 'none'} stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round"><path d=${ICONS[name]} /></svg>`;
}

// --- TOAST --------------------------------------------------------------------

const toast = signal(null);   // { text, error }
let toastTimer = null;

function notify(text, error = false) {
    toast.value = { text, error };
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.value = null, error ? 6000 : 3000);
}

function Toast() {
    const msg = toast.value;
    if (!msg) return null;
    return html`<div class="toast ${msg.error ? 'error' : ''}" onClick=${() => toast.value = null}>${msg.text}</div>`;
}

// --- AUTH ---------------------------------------------------------------------

const authenticated  = signal(null);   // null = checking session | true | false
const authConfigured = signal(true);   // set after session_check

async function checkSession() {
    try {
        const data = await api('session_check');
        authConfigured.value = data.configured;
        authenticated.value  = data.authenticated;
    } catch {
        authenticated.value = false;
    }
}

async function doLogout() {
    try { await api('logout'); } catch {}
    authenticated.value = false;
}

// Downloads the latest version from GitHub on the server and reloads the page
async function doUpdate() {
    if (!confirm('Update MyQuery to the latest version from GitHub?')) return;
    try {
        const data = await api('update');
        alert(`MyQuery updated (${data.files} files). The page will reload.`);
        location.reload();
    } catch (err) {
        alert('Update failed: ' + err.message);
    }
}

// --- STATE --------------------------------------------------------------------

const connections  = signal([]);
const rowLimit     = signal(lsGet('rowLimit', 1000));

// Object tree: open nodes are remembered, their data is loaded again on demand
const treeOpen     = signal(new Set(lsGet('treeOpen', [])));
const treeData     = signal({});   // key -> { loading, data, error }
const treeFilter   = signal('');

// Query tabs. The SQL lives outside the signals: typing must not re-render the results grid
const tabs         = signal(lsGet('tabs', null) ?? [{ id: 't1', title: 'Query 1', connId: null, db: '', auto: false }]);
const activeId     = signal(lsGet('activeId', tabs.value[0].id));
const tabRuns      = signal({});   // tab id -> { running, connId, results, skipped, error, totalMs }
const sqlStore     = lsGet('sqls', {});
let   tabSeq       = lsGet('tabSeq', 2);
if (!tabs.value.some(tab => tab.id === activeId.value)) activeId.value = tabs.value[0].id;

const history      = signal(lsGet('history', []));

// Layout
const sideWidth    = signal(lsGet('sideWidth', 280));
const editorHeight = signal(lsGet('editorHeight', 220));

// Dialogs
const connDialog   = signal(null);    // connection being edited ({} = new)
const connMgrOpen  = signal(false);
const tokensOpen   = signal(false);
const passwordOpen = signal(false);
const historyOpen  = signal(false);
const cellDialog   = signal(null);    // { column, value }
const importDialog = signal(null);    // { file, connId, db }
const importRun    = signal(null);    // progress of the import, see startImport

// --- PERSISTENCE --------------------------------------------------------------

effect(() => lsSet('treeOpen', [...treeOpen.value]));
effect(() => lsSet('tabs',     tabs.value));
effect(() => lsSet('activeId', activeId.value));
effect(() => lsSet('rowLimit', rowLimit.value));
effect(() => lsSet('history',  history.value));

// Layout sizes go to CSS variables: dragging a splitter does not re-render the app
effect(() => document.documentElement.style.setProperty('--side-w',   sideWidth.value + 'px'));
effect(() => document.documentElement.style.setProperty('--editor-h', editorHeight.value + 'px'));

let sqlSaveTimer = null;
function saveSqlsLater() {
    clearTimeout(sqlSaveTimer);
    sqlSaveTimer = setTimeout(() => {
        // Only the SQL of open tabs is kept
        const ids = new Set(tabs.value.map(tab => tab.id));
        for (const id of Object.keys(sqlStore)) { if (!ids.has(id)) delete sqlStore[id]; }
        lsSet('sqls', sqlStore);
    }, 400);
}

// --- CONNECTIONS --------------------------------------------------------------

async function loadConnections() {
    try {
        connections.value = await api('connections');
        // Tabs pointing to a deleted connection are left without one
        const ids = new Set(connections.value.map(conn => conn.id));
        if (tabs.value.some(tab => tab.connId && !ids.has(tab.connId))) {
            tabs.value = tabs.value.map(tab => tab.connId && !ids.has(tab.connId) ? { ...tab, connId: null, db: '' } : tab);
        }
    } catch (err) {
        notify(err.message, true);
    }
}

function connName(id) {
    return connections.value.find(conn => conn.id === id)?.name ?? '';
}

// --- TREE ---------------------------------------------------------------------

function nodeKey(...parts) {
    return JSON.stringify(parts);
}

function toggleOpen(key) {
    const next = new Set(treeOpen.value);
    next.has(key) ? next.delete(key) : next.add(key);
    treeOpen.value = next;
}

function setNode(key, patch) {
    treeData.value = { ...treeData.value, [key]: { ...treeData.value[key], ...patch } };
}

async function loadNode(key, loader) {
    setNode(key, { loading: true, error: null });
    try {
        setNode(key, { loading: false, data: await loader() });
    } catch (err) {
        setNode(key, { loading: false, error: err.message });
    }
}

// Forgets the data of a node: if it is open, it loads again
function refreshNode(key) {
    const next = { ...treeData.value };
    delete next[key];
    treeData.value = next;
}

// After DDL: forgets everything loaded for a connection
function refreshConn(connId) {
    const prefixes = ['c', 'd', 't'].map(kind => JSON.stringify([kind, connId]).slice(0, -1));
    const next     = {};
    for (const [key, val] of Object.entries(treeData.value)) {
        if (!prefixes.some(prefix => key.startsWith(prefix))) next[key] = val;
    }
    treeData.value = next;
}

const loaders = {
    dbs:     connId              => () => api('databases', { conn: connId }),
    objects: (connId, db)        => () => api('objects',   { conn: connId, db }),
    columns: (connId, db, table) => () => api('columns',   { conn: connId, db, table }),
};

// Data of a node; loads it the first time it is open
function useNodeData(key, open, loader) {
    const node = treeData.value[key];
    useEffect(() => {
        if (open && !node) loadNode(key, loader);
    }, [open, !!node]);
    return node;
}

const GROUPS = [
    // [key in the objects response, label, badge, type for SHOW CREATE]
    ['tables',     'Tables',     'T',  'TABLE'],
    ['views',      'Views',      'V',  'VIEW'],
    ['procedures', 'Procedures', 'P',  'PROCEDURE'],
    ['functions',  'Functions',  'F',  'FUNCTION'],
    ['triggers',   'Triggers',   'Tr', 'TRIGGER'],
    ['events',     'Events',     'E',  'EVENT'],
];

function Chevron({ open, onClick }) {
    return html`<span class="chevron ${open ? 'open' : ''}" onClick=${onClick}></span>`;
}

function NodeStatus({ node }) {
    if (!node || node.loading) return html`<div class="node-msg">Loading...</div>`;
    if (node.error)            return html`<div class="node-msg error">${node.error}</div>`;
    return null;
}

function Tree() {
    const conns = connections.value;
    if (!conns.length) {
        return html`<div class="tree-empty">
            No connections yet.
            <button class="btn btn-accent" onClick=${() => connDialog.value = {}}>Add a connection</button>
        </div>`;
    }
    return html`<div class="tree">
        ${conns.map(conn => html`<${ConnNode} conn=${conn} key=${conn.id} />`)}
    </div>`;
}

function ConnNode({ conn }) {
    const key  = nodeKey('c', conn.id);
    const open = treeOpen.value.has(key);
    const node = useNodeData(key, open, loaders.dbs(conn.id));

    return html`<div class="node">
        <div class="row lvl0" onClick=${() => toggleOpen(key)} title="${conn.user}@${conn.host}:${conn.port}">
            <${Chevron} open=${open} />
            <span class="badge b-conn">S</span>
            <span class="label strong">${conn.name}</span>
            <span class="row-actions">
                <button class="icon-btn" title="Refresh" onClick=${stop(() => refreshNode(key))}><${Icon} name="refresh" size=12 /></button>
                <button class="icon-btn" title="Edit connection" onClick=${stop(() => connDialog.value = conn)}><${Icon} name="edit" size=12 /></button>
            </span>
        </div>
        ${open && (node?.data
            ? node.data.map(db => html`<${DbNode} conn=${conn} db=${db} key=${db.name} />`)
            : html`<${NodeStatus} node=${node} />`)}
    </div>`;
}

function DbNode({ conn, db }) {
    const key    = nodeKey('d', conn.id, db.name);
    const open   = treeOpen.value.has(key);
    const node   = useNodeData(key, open, loaders.objects(conn.id, db.name));
    const filter = treeFilter.value.trim().toLowerCase();

    function newTabHere() {
        addTab({ connId: conn.id, db: db.name });
    }

    return html`<div class="node">
        <div class="row lvl1 ${db.system ? 'dim' : ''}" onClick=${() => toggleOpen(key)}>
            <${Chevron} open=${open} />
            <span class="badge b-db">D</span>
            <span class="label">${db.name}</span>
            <span class="row-actions">
                <button class="icon-btn" title="New query tab on this database" onClick=${stop(newTabHere)}><${Icon} name="tab" size=12 /></button>
                <button class="icon-btn" title="Refresh" onClick=${stop(() => refreshNode(key))}><${Icon} name="refresh" size=12 /></button>
            </span>
        </div>
        ${open && (node?.data
            ? GROUPS.map(([group, label, badge, type]) => {
                const items = node.data[group] ?? [];
                const shown = filter ? items.filter(item => item.name.toLowerCase().includes(filter)) : items;
                if (!items.length && group !== 'tables') return null;
                if (filter && !shown.length) return null;
                return html`<${GroupNode} key=${group} conn=${conn} db=${db.name}
                    group=${group} label=${label} badge=${badge} type=${type}
                    items=${shown} total=${items.length} forceOpen=${!!filter} />`;
            })
            : html`<${NodeStatus} node=${node} />`)}
    </div>`;
}

function GroupNode({ conn, db, group, label, badge, type, items, total, forceOpen }) {
    const key  = nodeKey('g', conn.id, db, group);
    const open = forceOpen || treeOpen.value.has(key);

    return html`<div class="node">
        <div class="row lvl2" onClick=${() => toggleOpen(key)}>
            <${Chevron} open=${open} />
            <span class="label muted">${label}</span>
            <span class="count">${items.length !== total ? `${items.length}/${total}` : total}</span>
        </div>
        ${open && items.map(item => group === 'tables'
            ? html`<${TableNode} key=${item.name} conn=${conn} db=${db} item=${item} />`
            : html`<${ObjectRow} key=${item.name} conn=${conn} db=${db} item=${item} group=${group} badge=${badge} type=${type} />`)}
    </div>`;
}

// Click: views show their rows, routines their definition. Ctrl+click: inserts the name.
function ObjectRow({ conn, db, item, group, badge, type }) {
    function onClick(evt) {
        if (evt.ctrlKey || evt.metaKey) { insertAtCursor(bkt(item.name)); return; }
        if (group === 'views') openSelect(conn.id, db, item.name);
        else                   openDefinition(conn.id, db, type, item.name);
    }
    const tip = item.table ? `${item.name} (on ${item.table})` : item.name;

    return html`<div class="row lvl3" onClick=${onClick} title="${tip} - Ctrl+click inserts the name">
        <span class="chevron-gap"></span>
        <span class="badge b-${group}">${badge}</span>
        <span class="label">${item.name}</span>
        ${group === 'views' && html`<span class="row-actions">
            <button class="icon-btn" title="Show CREATE VIEW" onClick=${stop(() => openDefinition(conn.id, db, type, item.name))}><${Icon} name="code" size=12 /></button>
        </span>`}
    </div>`;
}

function TableNode({ conn, db, item }) {
    const key  = nodeKey('t', conn.id, db, item.name);
    const open = treeOpen.value.has(key);
    const node = useNodeData(key, open, loaders.columns(conn.id, db, item.name));

    function onClick(evt) {
        if (evt.ctrlKey || evt.metaKey) { insertAtCursor(bkt(item.name)); return; }
        openSelect(conn.id, db, item.name);
    }
    const rows = item.rows !== null && item.rows !== undefined ? `~${item.rows.toLocaleString()} rows` : '';
    const tip  = [item.name, rows, item.engine, item.comment].filter(Boolean).join(' - ') + ' - Ctrl+click inserts the name';

    return html`<div class="node">
        <div class="row lvl3" onClick=${onClick} title=${tip}>
            <${Chevron} open=${open} onClick=${stop(() => toggleOpen(key))} />
            <span class="badge b-tables">T</span>
            <span class="label">${item.name}</span>
            <span class="row-actions">
                <button class="icon-btn" title="Show CREATE TABLE" onClick=${stop(() => openDefinition(conn.id, db, 'TABLE', item.name))}><${Icon} name="code" size=12 /></button>
            </span>
        </div>
        ${open && (node?.data
            ? node.data.map(col => html`<${ColumnRow} key=${col.name} col=${col} />`)
            : html`<${NodeStatus} node=${node} />`)}
    </div>`;
}

function ColumnRow({ col }) {
    const tip = [
        `${col.name} ${col.type}`,
        col.nullable ? 'NULL' : 'NOT NULL',
        col.default !== null ? `DEFAULT ${col.default}` : '',
        col.extra, col.comment,
    ].filter(Boolean).join(' - ') + ' - Click inserts the name';

    return html`<div class="row lvl4" onClick=${() => insertAtCursor(bkt(col.name))} title=${tip}>
        <span class="chevron-gap"></span>
        <span class="badge b-col ${col.key === 'PRI' ? 'pk' : ''}">${col.key === 'PRI' ? 'K' : 'c'}</span>
        <span class="label">${col.name}</span>
        <span class="col-type">${col.type}</span>
    </div>`;
}

function Sidebar() {
    return html`<aside class="sidebar">
        <div class="side-tools">
            <input class="side-filter" type="search" placeholder="Filter objects..."
                value=${treeFilter.value} onInput=${evt => treeFilter.value = evt.target.value} />
            <button class="icon-btn" title="New connection" onClick=${() => connDialog.value = {}}><${Icon} name="plus" /></button>
        </div>
        <${Tree} />
    </aside>`;
}

// --- TABS ---------------------------------------------------------------------

function activeTab() {
    return tabs.value.find(tab => tab.id === activeId.value) ?? tabs.value[0];
}

function updateTab(id, patch) {
    tabs.value = tabs.value.map(tab => tab.id === id ? { ...tab, ...patch } : tab);
}

function addTab(patch = {}) {
    const current = activeTab();
    const tab     = {
        id:     't' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6),
        title:  `Query ${tabSeq++}`,
        connId: current?.connId ?? connections.value[0]?.id ?? null,
        db:     current?.db ?? '',
        auto:   false,
        ...patch,
    };
    lsSet('tabSeq', tabSeq);
    tabs.value     = [...tabs.value, tab];
    activeId.value = tab.id;
    return tab;
}

function closeTab(id) {
    const tab = tabs.value.find(item => item.id === id);
    if (!tab) return;
    if (!tab.auto && (sqlStore[id] ?? '').trim() && !confirm(`Close "${tab.title}"? Its SQL will be lost.`)) return;

    const idx  = tabs.value.indexOf(tab);
    const rest = tabs.value.filter(item => item.id !== id);
    const runs = { ...tabRuns.value };
    delete runs[id];
    delete sqlStore[id];
    tabRuns.value = runs;
    saveSqlsLater();

    if (!rest.length) {
        tabs.value = [];
        addTab({ connId: tab.connId, db: tab.db });
        return;
    }
    tabs.value = rest;
    if (activeId.value === id) activeId.value = rest[Math.min(idx, rest.length - 1)].id;
}

function renameTab(tab) {
    const title = prompt('Tab name', tab.title);
    if (title && title.trim()) updateTab(tab.id, { title: title.trim(), auto: false });
}

function setTabSql(id, sql) {
    sqlStore[id] = sql;
    saveSqlsLater();
    if (id === activeId.value && editorEl) editorEl.value = sql;
}

// Puts SQL in the active tab if it is empty or was filled by the tree; otherwise opens a new tab
function openInTab({ title = null, connId, db, sql, run = false }) {
    let tab = activeTab();
    if (!tab.auto && (sqlStore[tab.id] ?? '').trim() !== '') tab = addTab();
    updateTab(tab.id, { ...(title ? { title } : {}), connId, db, auto: true });
    activeId.value = tab.id;
    setTabSql(tab.id, sql);
    if (run) runTab(tab.id, sql);
}

function openSelect(connId, db, table) {
    openInTab({ title: table, connId, db, sql: `SELECT * FROM ${bkt(table)} LIMIT 100;`, run: true });
}

async function openDefinition(connId, db, type, name) {
    try {
        const data = await api('definition', { conn: connId, db, type, name });
        let   sql  = data.sql.trim();
        if (['PROCEDURE', 'FUNCTION', 'TRIGGER', 'EVENT'].includes(type)) {
            // Ready to edit and run again: uncomment the DROP
            sql = `-- DROP ${type} IF EXISTS ${bkt(name)};\n\nDELIMITER $$\n${sql} $$\nDELIMITER ;\n`;
        } else {
            sql += ';\n';
        }
        openInTab({ title: name, connId, db, sql });
    } catch (err) {
        notify(err.message, true);
    }
}

function TabsBar() {
    const runs = tabRuns.value;
    return html`<div class="tabs">
        ${tabs.value.map(tab => {
            const where = [connName(tab.connId), tab.db].filter(Boolean).join(' / ');
            return html`<div key=${tab.id} class="tab ${tab.id === activeId.value ? 'active' : ''}"
                    title="${tab.title}${where ? ' - ' + where : ''} (double click: rename, middle click: close)"
                    onClick=${() => activeId.value = tab.id}
                    onDblClick=${() => renameTab(tab)}
                    onAuxClick=${evt => evt.button === 1 && closeTab(tab.id)}>
                ${runs[tab.id]?.running && html`<span class="spinner"></span>`}
                <span class="tab-title">${tab.title}</span>
                <button class="tab-close" title="Close" onClick=${stop(() => closeTab(tab.id))}><${Icon} name="close" size=11 /></button>
            </div>`;
        })}
        <button class="tab-add" title="New tab" onClick=${() => addTab()}><${Icon} name="plus" size=13 /></button>
    </div>`;
}

// --- RUN ----------------------------------------------------------------------

function setRun(id, patch) {
    tabRuns.value = { ...tabRuns.value, [id]: { ...tabRuns.value[id], ...patch } };
}

function pushHistory(sql, connId, db) {
    const item = { sql: sql.trim(), connId, db, at: Date.now() };
    const rest = history.value.filter(old => !(old.sql === item.sql && old.connId === connId && old.db === db));
    history.value = [item, ...rest].slice(0, 300);
}

async function runTab(id, sql) {
    const tab = tabs.value.find(item => item.id === id);
    if (!tab) return;
    if (!tab.connId)  { notify('Choose a connection first', true); return; }
    if (!sql.trim())  return;
    if (tabRuns.value[id]?.running) return;

    setRun(id, { running: true, connId: tab.connId, results: null, error: null, skipped: 0 });
    pushHistory(sql, tab.connId, tab.db);
    const started = performance.now();
    try {
        const data = await api('query', { conn: tab.connId, db: tab.db, sql: b64(sql), limit: rowLimit.value });
        setRun(id, { running: false, results: data.results, skipped: data.skipped, totalMs: Math.round(performance.now() - started) });
        // USE changed the database of the session: the tab follows it
        if ((data.db ?? '') !== (tab.db ?? '')) updateTab(id, { db: data.db ?? '' });
        // The structure may have changed: the tree reloads what is open
        if (data.results.some(res => res.ddl && res.kind !== 'error')) refreshConn(tab.connId);
    } catch (err) {
        setRun(id, { running: false, error: err.message });
    }
}

// Runs the selection, or the whole editor if nothing is selected
function runActive() {
    const tab  = activeTab();
    const full = editorEl ? editorEl.value : (sqlStore[tab.id] ?? '');
    const sel  = editorEl && editorEl.selectionStart !== editorEl.selectionEnd
        ? full.slice(editorEl.selectionStart, editorEl.selectionEnd)
        : full;
    runTab(tab.id, sel);
}

// --- TOOLBAR ------------------------------------------------------------------

// Database names of a connection, for a select. The current one is always in the list.
function useDbNames(connId, current) {
    const dbsKey = nodeKey('c', connId);
    const dbs    = treeData.value[dbsKey]?.data ?? [];

    useEffect(() => {
        if (connId && !treeData.value[dbsKey]) loadNode(dbsKey, loaders.dbs(connId));
    }, [connId]);

    const dbNames = dbs.map(db => db.name);
    if (current && !dbNames.includes(current)) dbNames.unshift(current);
    return dbNames;
}

function Toolbar({ tab }) {
    const dbNames = useDbNames(tab.connId, tab.db);
    const run     = tabRuns.value[tab.id];

    return html`<div class="toolbar">
        <select class="sel" value=${tab.connId ?? ''} onChange=${evt => updateTab(tab.id, { connId: evt.target.value, db: '' })}>
            <option value="" disabled>Connection...</option>
            ${connections.value.map(conn => html`<option value=${conn.id}>${conn.name}</option>`)}
        </select>
        <select class="sel" value=${tab.db ?? ''} onChange=${evt => updateTab(tab.id, { db: evt.target.value })}>
            <option value="">(no database)</option>
            ${dbNames.map(name => html`<option value=${name}>${name}</option>`)}
        </select>
        <button class="btn btn-accent btn-run" onClick=${runActive} disabled=${run?.running} title="Run the selection or the whole editor (Ctrl+Enter)">
            <${Icon} name="play" size=11 fill=${true} /> ${run?.running ? 'Running...' : 'Run'}
        </button>
        <span class="hint">Ctrl+Enter</span>
        <span class="toolbar-end">
            <label class="limit" title="Maximum rows shown per result">
                Limit
                <input type="number" min="1" max="100000" value=${rowLimit.value}
                    onChange=${evt => rowLimit.value = clamp(parseInt(evt.target.value, 10) || 1000, 1, 100000)} />
            </label>
            <button class="btn" onClick=${pickImportFile} title="Run a .sql file, like mysql < backup.sql (you can also drop it on the page)"><${Icon} name="upload" size=12 /> Import</button>
            <button class="btn" onClick=${() => historyOpen.value = true} title="Query history"><${Icon} name="history" size=12 /> History</button>
        </span>
    </div>`;
}

// --- EDITOR -------------------------------------------------------------------

let editorEl = null;   // the textarea of the active tab

function insertAtCursor(text) {
    if (!editorEl) return;
    editorEl.focus();
    // execCommand keeps the browser undo history; setRangeText is the fallback
    if (!document.execCommand('insertText', false, text)) {
        editorEl.setRangeText(text, editorEl.selectionStart, editorEl.selectionEnd, 'end');
        editorEl.dispatchEvent(new Event('input', { bubbles: true }));
    }
}

function Editor({ tab }) {
    const ref = useRef(null);

    // Uncontrolled textarea: its value is set when the tab changes, not on every render
    useEffect(() => {
        editorEl = ref.current;
        ref.current.value = sqlStore[tab.id] ?? '';
        ref.current.focus();
    }, [tab.id]);

    function onInput(evt) {
        sqlStore[tab.id] = evt.target.value;
        saveSqlsLater();
        if (tab.auto) updateTab(tab.id, { auto: false });   // edited by hand: the tree no longer reuses this tab
    }

    function onKeyDown(evt) {
        if ((evt.ctrlKey || evt.metaKey) && evt.key === 'Enter') {
            evt.preventDefault();
            runActive();
        } else if (evt.key === 'Tab' && !evt.ctrlKey && !evt.altKey) {
            evt.preventDefault();
            insertAtCursor('    ');
        }
    }

    return html`<textarea ref=${ref} class="editor-area" spellcheck=${false}
        autocomplete="off" autocapitalize="off"
        placeholder="SELECT ...   (Ctrl+Enter runs the selection or everything; several statements separated by ; and DELIMITER are supported)"
        onInput=${onInput} onKeyDown=${onKeyDown}></textarea>`;
}

// --- SPLITTERS ----------------------------------------------------------------

function startDrag(evt, axis) {
    evt.preventDefault();
    const startPos = axis === 'x' ? evt.clientX : evt.clientY;
    const startVal = axis === 'x' ? sideWidth.value : editorHeight.value;
    document.body.classList.add(axis === 'x' ? 'dragging-x' : 'dragging-y');

    function onMove(moveEvt) {
        const delta = (axis === 'x' ? moveEvt.clientX : moveEvt.clientY) - startPos;
        if (axis === 'x') sideWidth.value    = clamp(startVal + delta, 180, 700);
        else              editorHeight.value = clamp(startVal + delta, 60, window.innerHeight - 160);
    }
    function onUp() {
        window.removeEventListener('pointermove', onMove);
        window.removeEventListener('pointerup',   onUp);
        document.body.classList.remove('dragging-x', 'dragging-y');
        lsSet('sideWidth',    sideWidth.value);
        lsSet('editorHeight', editorHeight.value);
    }
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup',   onUp);
}

// --- RESULTS ------------------------------------------------------------------

const NUMERIC_TYPES = new Set(['TINY', 'SHORT', 'LONG', 'LONGLONG', 'INT24', 'FLOAT', 'DOUBLE', 'NEWDECIMAL', 'DECIMAL', 'YEAR']);
const CELL_MAX      = 200;   // longer values are cut in the grid; double click shows them whole

function Results({ tab }) {
    const run = tabRuns.value[tab.id];

    if (!run) {
        return html`<div class="results"><div class="results-empty">
            <p><b>Ctrl+Enter</b> runs the selection, or the whole editor.</p>
            <p>Click a table in the tree to see its rows. <b>Ctrl+click</b> inserts its name.</p>
        </div></div>`;
    }
    if (run.running) return html`<div class="results"><div class="results-empty"><span class="spinner"></span> Running...</div></div>`;
    if (run.error)   return html`<div class="results"><div class="res-error">${run.error}</div></div>`;

    const results = run.results ?? [];
    const single  = results.length === 1 && results[0].kind === 'rows';
    return html`<div class="results ${single ? 'single' : ''}">
        ${results.length > 1 && html`<div class="res-summary">${results.length} results - ${run.totalMs} ms</div>`}
        ${results.map((res, idx) => html`<${ResultBlock} key=${idx} res=${res} connId=${run.connId} />`)}
        ${run.skipped > 0 && html`<div class="res-skipped">${run.skipped} statement(s) not executed after the error</div>`}
    </div>`;
}

function shortSql(sql) {
    const flat = sql.replace(/\s+/g, ' ').trim();
    return flat.length > 140 ? flat.slice(0, 140) + '...' : flat;
}

function ResultBlock({ res, connId }) {
    const [sort, setSort] = useState(null);   // { col, desc }

    const head = (meta, actions = null) => html`<div class="res-head">
        <code class="res-sql" title=${res.sql}>${shortSql(res.sql)}</code>
        <span class="res-meta">${meta}</span>
        ${actions}
    </div>`;

    if (res.kind === 'error') {
        return html`<div class="res-block">
            ${head(`${res.time_ms} ms`)}
            <div class="res-error">${res.error}</div>
        </div>`;
    }

    if (res.kind === 'affected') {
        return html`<div class="res-block">
            ${head(`${res.time_ms} ms`)}
            <div class="res-ok">
                ${res.affected} row(s) affected${res.insert_id ? ` - insert id ${res.insert_id}` : ''}
            </div>
        </div>`;
    }

    const cols = res.columns;
    let   rows = res.rows;
    if (sort) {
        const numeric = NUMERIC_TYPES.has(cols[sort.col].type);
        rows = [...rows].sort((rowA, rowB) => {
            const valA = rowA[sort.col];
            const valB = rowB[sort.col];
            if (valA === null && valB === null) return 0;
            if (valA === null) return 1;   // NULL always at the end
            if (valB === null) return -1;
            const cmp = numeric ? Number(valA) - Number(valB) : String(valA).localeCompare(String(valB));
            return sort.desc ? -cmp : cmp;
        });
    }

    function toggleSort(colIdx) {
        if (!sort || sort.col !== colIdx) setSort({ col: colIdx, desc: false });
        else if (!sort.desc)              setSort({ col: colIdx, desc: true });
        else                              setSort(null);
    }

    const meta = html`${res.count.toLocaleString()} row(s)${res.truncated
        ? html` <span class="warn" title="Raise the Limit or add LIMIT/WHERE to see more">(cut at the limit)</span>`
        : ''} - ${res.time_ms} ms`;

    const actions = html`<span class="res-actions">
        <button class="btn btn-sm" title="Export every row (runs the statement again without limit)" onClick=${() => exportResult(res, connId, 'csv')}><${Icon} name="download" size=11 /> CSV</button>
        <button class="btn btn-sm" title="Export every row (runs the statement again without limit)" onClick=${() => exportResult(res, connId, 'json')}><${Icon} name="download" size=11 /> JSON</button>
    </span>`;

    return html`<div class="res-block">
        ${head(meta, actions)}
        <div class="grid-wrap">
            <table class="grid">
                <thead><tr>
                    <th class="rownum">#</th>
                    ${cols.map((col, colIdx) => html`<th onClick=${() => toggleSort(colIdx)}
                            title="${col.table ? col.table + '.' : ''}${col.name} ${col.type} - click to sort">
                        ${col.name}${sort?.col === colIdx ? (sort.desc ? ' ▼' : ' ▲') : ''}
                    </th>`)}
                </tr></thead>
                <tbody>
                    ${rows.map((row, rowIdx) => html`<tr>
                        <td class="rownum">${rowIdx + 1}</td>
                        ${row.map((val, colIdx) => html`<${Cell} val=${val} col=${cols[colIdx]} />`)}
                    </tr>`)}
                </tbody>
            </table>
            ${!rows.length && html`<div class="grid-empty">No rows</div>`}
        </div>
    </div>`;
}

function Cell({ val, col }) {
    if (val === null) return html`<td class="null">NULL</td>`;
    const numeric = NUMERIC_TYPES.has(col.type);
    const long    = val.length > CELL_MAX;
    return html`<td class=${numeric ? 'num' : ''} onDblClick=${() => cellDialog.value = { column: col.name, value: val }}>
        ${long ? val.slice(0, CELL_MAX) + '...' : val}
    </td>`;
}

async function exportResult(res, connId, format) {
    try {
        const resp = await fetch('api.php?action=export', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ conn: connId, db: res.db ?? '', sql: b64(res.sql), format }),
        });
        // Success comes as an attachment; an error comes as JSON
        const disposition = resp.headers.get('Content-Disposition') ?? '';
        if (!disposition.includes('attachment')) {
            let msg = `Export failed (HTTP ${resp.status})`;
            try {
                const json = await resp.json();
                if (json.code === 'auth_required') authenticated.value = false;
                msg = json.error ?? msg;
            } catch {}
            throw new Error(msg);
        }
        const blob = await resp.blob();
        const name = disposition.match(/filename="([^"]+)"/)?.[1] ?? `query.${format}`;
        const link = document.createElement('a');
        link.href     = URL.createObjectURL(blob);
        link.download = name;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 2000);
    } catch (err) {
        notify(err.message, true);
    }
}

// --- DIALOGS ------------------------------------------------------------------

function Modal({ title, onClose, wide = false, children }) {
    useEffect(() => {
        const onKey = evt => { if (evt.key === 'Escape') onClose(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);
    return html`<div class="overlay" onMouseDown=${evt => evt.target === evt.currentTarget && onClose()}>
        <div class="modal ${wide ? 'wide' : ''}">
            <div class="modal-title">${title}</div>
            ${children}
        </div>
    </div>`;
}

function ConnectionDialog() {
    const base  = connDialog.value;
    const isNew = !base.id;
    const [form, setForm]       = useState({
        name: base.name ?? '', host: base.host ?? 'localhost',
        port: base.port ?? 3306, user: base.user ?? '', pass: '',
    });
    const [passTouched, setPT]  = useState(isNew);
    const [msg, setMsg]         = useState(null);
    const [testing, setTesting] = useState(false);

    function set(field) {
        return evt => {
            if (field === 'pass') setPT(true);
            setForm(prev => ({ ...prev, [field]: evt.target.value }));
        };
    }

    // Editing without touching the password: the server keeps (and tests with) the saved one
    function payload() {
        return { id: base.id, ...form, keep_pass: !passTouched };
    }

    function close() { connDialog.value = null; }

    async function doTest() {
        setTesting(true); setMsg(null);
        try {
            const data = await api('test_connection', payload());
            setMsg({ ok: true, text: `Connected: MySQL ${data.version}` });
        } catch (err) { setMsg({ ok: false, text: err.message }); }
        finally       { setTesting(false); }
    }

    async function doSave() {
        if (!form.name.trim() || !form.host.trim()) { setMsg({ ok: false, text: 'Name and host are required' }); return; }
        try {
            await api('save_connection', payload());
            if (!isNew) refreshConn(base.id);
            await loadConnections();
            close();
        } catch (err) { setMsg({ ok: false, text: err.message }); }
    }

    async function doDelete() {
        if (!confirm(`Delete the connection "${base.name}"?`)) return;
        try {
            await api('delete_connection', { id: base.id });
            refreshConn(base.id);
            await loadConnections();
            close();
        } catch (err) { setMsg({ ok: false, text: err.message }); }
    }

    return html`<${Modal} title=${isNew ? 'New connection' : 'Edit connection'} onClose=${close}>
        <div class="field">
            <label>Name</label>
            <input type="text" value=${form.name} onInput=${set('name')} placeholder="My hosting" />
        </div>
        <div class="modal-row">
            <div class="field" style="flex:3">
                <label>Host</label>
                <input type="text" value=${form.host} onInput=${set('host')} placeholder="localhost" />
            </div>
            <div class="field" style="flex:1">
                <label>Port</label>
                <input type="number" value=${form.port} onInput=${set('port')} placeholder="3306" />
            </div>
        </div>
        <div class="modal-row">
            <div class="field">
                <label>User</label>
                <input type="text" value=${form.user} onInput=${set('user')} autocomplete="off" />
            </div>
            <div class="field">
                <label>Password</label>
                <input type="password" value=${form.pass} onInput=${set('pass')} autocomplete="new-password"
                    placeholder=${isNew ? '' : (passTouched ? '(empty)' : '(unchanged)')} />
            </div>
        </div>
        ${msg && html`<div class="test-msg ${msg.ok ? 'ok' : 'err'}">${msg.text}</div>`}
        <div class="modal-actions">
            ${!isNew && html`<button class="btn btn-danger" onClick=${doDelete}>Delete</button>`}
            <span class="spacer"></span>
            <button class="btn" onClick=${doTest} disabled=${testing}>${testing ? 'Testing...' : 'Test'}</button>
            <button class="btn" onClick=${close}>Cancel</button>
            <button class="btn btn-accent" onClick=${doSave}>Save</button>
        </div>
    </${Modal}>`;
}

// Hidden while ConnectionDialog is open, and shown again when it closes
function ConnManagerDialog() {
    const conns         = connections.value;
    const [msg, setMsg] = useState(null);

    function close() { connMgrOpen.value = false; }

    async function doDuplicate(conn) {
        setMsg(null);
        try {
            await api('duplicate_connection', { id: conn.id });
            await loadConnections();
        } catch (err) { setMsg(err.message); }
    }

    async function doDelete(conn) {
        if (!confirm(`Delete the connection "${conn.name}"?`)) return;
        setMsg(null);
        try {
            await api('delete_connection', { id: conn.id });
            refreshConn(conn.id);
            await loadConnections();
        } catch (err) { setMsg(err.message); }
    }

    return html`<${Modal} title="Manage connections" onClose=${close}>
        ${!conns.length && html`<p class="modal-text">No connections configured</p>`}
        ${conns.map(conn => html`<div class="conn-mgr-item" key=${conn.id}>
            <div class="conn-mgr-info">
                <div class="conn-mgr-name">${conn.name}</div>
                <div class="conn-mgr-host">${conn.user}@${conn.host}:${conn.port}</div>
            </div>
            <div class="conn-mgr-actions">
                <button class="btn btn-sm" title="Edit" onClick=${() => connDialog.value = conn}><${Icon} name="edit" size=12 /></button>
                <button class="btn btn-sm" title="Duplicate" onClick=${() => doDuplicate(conn)}><${Icon} name="copy" size=12 /></button>
                <button class="btn btn-sm btn-danger" title="Delete" onClick=${() => doDelete(conn)}><${Icon} name="close" size=12 /></button>
            </div>
        </div>`)}
        ${msg && html`<div class="test-msg err">${msg}</div>`}
        <div class="modal-actions">
            <button class="btn" onClick=${close}>Close</button>
            <button class="btn btn-accent" onClick=${() => connDialog.value = {}}><${Icon} name="plus" size=12 /> New connection</button>
        </div>
    </${Modal}>`;
}

function TokensDialog() {
    const [list, setList]     = useState(null);
    const [form, setForm]     = useState({ name: '', scope: 'read', all: true, conns: [] });
    const [created, setCreated] = useState(null);   // { name, token }
    const [msg, setMsg]       = useState(null);

    async function load() {
        try { setList(await api('tokens')); }
        catch (err) { setMsg(err.message); }
    }
    useEffect(() => { load(); }, []);

    function toggleConn(id) {
        setForm(prev => ({
            ...prev,
            conns: prev.conns.includes(id) ? prev.conns.filter(item => item !== id) : [...prev.conns, id],
        }));
    }

    async function doCreate() {
        setMsg(null);
        if (!form.all && !form.conns.length) { setMsg('Choose at least one connection'); return; }
        try {
            const data = await api('token_create', { name: form.name.trim(), scope: form.scope, conns: form.all ? null : form.conns });
            setCreated({ name: form.name.trim(), token: data.token });
            setForm({ name: '', scope: 'read', all: true, conns: [] });
            load();
        } catch (err) { setMsg(err.message); }
    }

    async function doDelete(name) {
        if (!confirm(`Delete the token "${name}"? Whoever uses it will lose access.`)) return;
        try { await api('token_delete', { name }); load(); }
        catch (err) { setMsg(err.message); }
    }

    function connsLabel(conns) {
        if (conns === null)  return 'all connections';
        if (!conns.length)   return 'no connection';
        return conns.map(id => connName(id) || id).join(', ');
    }

    const baseUrl = location.href.replace(/[#?].*$/, '').replace(/[^/]*$/, '') + 'restapi/v1';
    const sample  = created && `curl -X POST -H "Authorization: Bearer ${created.token}" \\\n  -d '{"conn":"${connections.value[0]?.id ?? 'CONN_ID'}","db":"mydb","sql":"SELECT 1"}' \\\n  ${baseUrl}/query`;

    return html`<${Modal} title="REST API tokens" onClose=${() => tokensOpen.value = false} wide=${true}>
        <p class="modal-text">
            Tokens give other Applications and AI agents access to our application.
            A <b>read</b> token only runs SELECT, SHOW, DESCRIBE, EXPLAIN and WITH, inside a read-only transaction.
            A <b>write</b> token runs <b>any SQL</b>. The full specification is in <a href="openapi.yaml" target="_blank">openapi.yaml</a>.
        </p>

        ${created && html`<div class="token-created">
            <div>Token <b>${created.name}</b> created. Copy it now: it will not be shown again.</div>
            <div class="token-value">
                <code>${created.token}</code>
                <button class="btn btn-sm" onClick=${() => navigator.clipboard?.writeText(created.token).then(() => notify('Token copied'))}>Copy</button>
            </div>
            <pre class="token-sample">${sample}</pre>
        </div>`}

        <table class="info-table">
            <thead><tr><th>Name</th><th>Scope</th><th>Connections</th><th>Created</th><th></th></tr></thead>
            <tbody>
                ${list === null && html`<tr><td colspan="5">Loading...</td></tr>`}
                ${list && !list.length && html`<tr><td colspan="5" class="muted">No tokens yet</td></tr>`}
                ${list && list.map(token => html`<tr key=${token.name}>
                    <td>${token.name}</td>
                    <td><span class="scope ${token.scope}">${token.scope}</span></td>
                    <td>${connsLabel(token.conns)}</td>
                    <td>${(token.created ?? '').slice(0, 16).replace('T', ' ')}</td>
                    <td><button class="btn btn-sm btn-danger" onClick=${() => doDelete(token.name)}>Delete</button></td>
                </tr>`)}
            </tbody>
        </table>

        <div class="modal-subtitle">New token</div>
        <div class="modal-row">
            <div class="field" style="flex:2">
                <label>Name</label>
                <input type="text" value=${form.name} placeholder="claude" onInput=${evt => setForm({ ...form, name: evt.target.value })} />
            </div>
            <div class="field" style="flex:1">
                <label>Scope</label>
                <select class="sel" value=${form.scope} onChange=${evt => setForm({ ...form, scope: evt.target.value })}>
                    <option value="read">read</option>
                    <option value="write">write</option>
                </select>
            </div>
        </div>
        <div class="field">
            <label class="check"><input type="checkbox" checked=${form.all} onChange=${evt => setForm({ ...form, all: evt.target.checked })} /> Every connection (also the ones added later)</label>
            ${!form.all && html`<div class="conn-checks">
                ${connections.value.map(conn => html`<label class="check" key=${conn.id}>
                    <input type="checkbox" checked=${form.conns.includes(conn.id)} onChange=${() => toggleConn(conn.id)} /> ${conn.name}
                </label>`)}
            </div>`}
        </div>
        ${msg && html`<div class="test-msg err">${msg}</div>`}
        <div class="modal-actions">
            <button class="btn" onClick=${() => tokensOpen.value = false}>Close</button>
            <button class="btn btn-accent" onClick=${doCreate} disabled=${!form.name.trim()}>Create token</button>
        </div>
    </${Modal}>`;
}

function PasswordDialog() {
    const [oldPass, setOld] = useState('');
    const [newPass, setNew] = useState('');
    const [msg, setMsg]     = useState(null);

    async function doSave() {
        try {
            await api('change_password', { old_password: oldPass, new_password: newPass });
            passwordOpen.value = false;
            notify('Password changed');
        } catch (err) { setMsg(err.message); }
    }

    return html`<${Modal} title="Change the master password" onClose=${() => passwordOpen.value = false}>
        <div class="field">
            <label>Current password</label>
            <input type="password" value=${oldPass} onInput=${evt => setOld(evt.target.value)} autocomplete="current-password" />
        </div>
        <div class="field">
            <label>New password (8 characters minimum)</label>
            <input type="password" value=${newPass} onInput=${evt => setNew(evt.target.value)} autocomplete="new-password" />
        </div>
        ${msg && html`<div class="test-msg err">${msg}</div>`}
        <div class="modal-actions">
            <button class="btn" onClick=${() => passwordOpen.value = false}>Cancel</button>
            <button class="btn btn-accent" onClick=${doSave}>Save</button>
        </div>
    </${Modal}>`;
}

function HistoryDialog() {
    const [filter, setFilter] = useState('');
    const needle = filter.trim().toLowerCase();
    const items  = history.value.filter(item => !needle || item.sql.toLowerCase().includes(needle)).slice(0, 200);

    function pick(item) {
        historyOpen.value = false;
        openInTab({ connId: item.connId, db: item.db, sql: item.sql });
    }

    function clearAll() {
        if (confirm('Delete the whole query history?')) history.value = [];
    }

    return html`<${Modal} title="Query history" onClose=${() => historyOpen.value = false} wide=${true}>
        <input class="side-filter wide" type="search" placeholder="Search..." value=${filter}
            onInput=${evt => setFilter(evt.target.value)} autofocus />
        <div class="history-list">
            ${!items.length && html`<div class="muted">Nothing here</div>`}
            ${items.map(item => html`<div class="history-item" onClick=${() => pick(item)}>
                <div class="history-meta">
                    ${new Date(item.at).toLocaleString()} - ${connName(item.connId) || '?'}${item.db ? ' / ' + item.db : ''}
                </div>
                <pre class="history-sql">${item.sql.length > 600 ? item.sql.slice(0, 600) + '...' : item.sql}</pre>
            </div>`)}
        </div>
        <div class="modal-actions">
            <button class="btn btn-danger" onClick=${clearAll}>Clear</button>
            <span class="spacer"></span>
            <button class="btn" onClick=${() => historyOpen.value = false}>Close</button>
        </div>
    </${Modal}>`;
}

function CellDialog() {
    const cell = cellDialog.value;
    let   text = cell.value;
    // JSON is shown indented
    if (/^\s*[[{]/.test(text)) {
        try { text = JSON.stringify(JSON.parse(text), null, 2); } catch {}
    }
    return html`<${Modal} title=${cell.column} onClose=${() => cellDialog.value = null} wide=${true}>
        <pre class="cell-value">${text}</pre>
        <div class="modal-actions">
            <button class="btn" onClick=${() => navigator.clipboard?.writeText(cell.value).then(() => notify('Copied'))}>Copy</button>
            <button class="btn" onClick=${() => cellDialog.value = null}>Close</button>
        </div>
    </${Modal}>`;
}

// --- IMPORT -------------------------------------------------------------------
// Runs a script file like "mysql < backup.sql". The file is not loaded in memory: it is sent in
// pieces, and the server says how far it got (always the end of a statement) to cut the next one.

const PIECE_SIZE     = 1024 * 1024;
const PIECE_MAX      = 64 * 1024 * 1024;   // a statement bigger than this is not a statement
const IMPORT_ERR_MAX = 200;                // errors listed; all of them are counted

function fmtBytes(bytes) {
    if (bytes < 1024)        return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

function pickImportFile() {
    const input    = document.createElement('input');
    input.type     = 'file';
    input.accept   = '.sql,.gz,.txt';
    input.onchange = () => input.files[0] && openImport(input.files[0]);
    input.click();
}

function openImport(file) {
    if (importRun.value?.running) { notify('There is an import running', true); return; }
    const tab          = activeTab();
    importRun.value    = null;
    importDialog.value = { file, connId: tab.connId, db: tab.db ?? '' };
}

function closeImport() {
    if (importRun.value?.running) return;
    importDialog.value = null;
    importRun.value    = null;
}

async function packPiece(blob) {
    let data = blob;
    if ('CompressionStream' in window) {
        data = await new Response(blob.stream().pipeThrough(new CompressionStream('gzip'))).blob();
    }
    return new Blob([bytesToB64(new Uint8Array(await data.arrayBuffer()))]);
}

// Unpacks a .gz and returns the content and the offset where the SQL starts
async function readScript(file) {
    let   blob = file;
    const head = new Uint8Array(await file.slice(0, 2).arrayBuffer());
    if (head[0] === 0x1F && head[1] === 0x8B) {
        if (!('DecompressionStream' in window)) throw new Error('This browser cannot read .gz files: unpack it first');
        try   { blob = await new Response(file.stream().pipeThrough(new DecompressionStream('gzip'))).blob(); }
        catch { throw new Error('The .gz file is damaged'); }
    }
    const bom = new Uint8Array(await blob.slice(0, 3).arrayBuffer());
    if ((bom[0] === 0xFF && bom[1] === 0xFE) || (bom[0] === 0xFE && bom[1] === 0xFF)) {
        // Typical of "mysqldump > file.sql" in PowerShell
        throw new Error('The file is encoded in UTF-16. Save it as UTF-8 and try again.');
    }
    const hasBom = bom[0] === 0xEF && bom[1] === 0xBB && bom[2] === 0xBF;
    return { blob, start: hasBom ? 3 : 0 };
}

async function startImport({ file, connId, db, force }) {
    const started = performance.now();
    const patch   = data => importRun.value = { ...importRun.value, ...data, ms: performance.now() - started };

    importRun.value = {
        running: true, stopping: false, outcome: null,   // outcome: done | stopped | failed
        offset: 0, total: file.size, line: 1, db, statements: 0, affected: 0,
        errors: [], errorCount: 0, message: null, ms: 0,
    };
    try {
        const { blob, start } = await readScript(file);
        let offset = start;
        let line   = 1;
        let size   = PIECE_SIZE;
        let state  = b64(JSON.stringify({ db }));
        let asFile = true;   // false when the server does not accept file uploads
        patch({ total: blob.size });

        while (offset < blob.size) {
            if (importRun.value.stopping) {
                patch({ running: false, outcome: 'stopped', message: `Stopped before line ${line}. What was already run stays in the database.` });
                return;
            }
            const final = offset + size >= blob.size;
            const form  = new FormData();
            form.append('conn',  connId);
            form.append('state', state);
            form.append('final', final ? '1' : '');
            form.append('force', force ? '1' : '');
            const piece = await packPiece(blob.slice(offset, offset + size));
            let   data;
            if (asFile) {
                form.append('piece', piece, 'piece.txt');
                try { data = await api('import', form); }
                catch (err) {
                    if (err.code !== 'upload_failed') throw err;
                    // Nothing was run. Again as a normal field, which does not need the temporary folder of PHP
                    console.warn(err.message);
                    asFile = false;
                    form.delete('piece');
                }
            }
            if (!asFile) {
                form.append('piece', await piece.text());
                data = await api('import', form);
            }

            const run    = importRun.value;
            const errors = data.errors.map(item => ({ ...item, line: item.line + line }));
            offset += data.consumed;
            line   += data.lines;
            state   = data.state;
            patch({
                offset, line,
                db:         data.db ?? run.db,
                statements: run.statements + data.statements,
                affected:   run.affected   + data.affected,
                errors:     [...run.errors, ...errors].slice(0, IMPORT_ERR_MAX),
                errorCount: run.errorCount + data.error_count,
            });

            if (data.stopped) {
                const undone = data.rolled_back ? ' The transaction that was open has been rolled back.' : '';
                patch({ running: false, outcome: 'failed', message: `Stopped at the error. What was run before it stays in the database.${undone}` });
                return;
            }
            if (data.consumed > 0) {
                size = PIECE_SIZE;
            } else {
                // Not even one statement fits in the piece
                size *= 2;
                if (size > PIECE_MAX) throw new Error(`The statement at line ${line} is too big or never ends (a quote not closed?)`);
            }
        }
        patch({ running: false, outcome: 'done' });
    } catch (err) {
        const run = importRun.value;
        patch({ running: false, outcome: 'failed', message: `${err.message}\nThe last confirmed position is line ${run.line}; some statements after it may have been run.` });
    } finally {
        refreshConn(connId);
    }
}

function ImportDialog() {
    const { file, connId, db } = importDialog.value;
    const [force, setForce]    = useState(false);
    const dbNames              = useDbNames(connId, db);
    const run                  = importRun.value;

    // Leaving the page would cut the import in half
    useEffect(() => {
        if (!run?.running) return;
        const onLeave = evt => evt.preventDefault();
        window.addEventListener('beforeunload', onLeave);
        return () => window.removeEventListener('beforeunload', onLeave);
    }, [!!run?.running]);

    const percent = run ? (run.total ? Math.floor(run.offset / run.total * 100) : 100) : 0;

    return html`<${Modal} title="Import a SQL file" onClose=${closeImport} wide=${true}>
        <div class="import-file"><b>${file.name}</b> <span class="muted">${fmtBytes(file.size)}</span></div>

        ${!run && html`
            <div class="modal-row">
                <div class="field">
                    <label>Connection</label>
                    <select class="sel" value=${connId ?? ''} onChange=${evt => importDialog.value = { file, connId: evt.target.value, db: '' }}>
                        <option value="" disabled>Connection...</option>
                        ${connections.value.map(conn => html`<option value=${conn.id}>${conn.name}</option>`)}
                    </select>
                </div>
                <div class="field">
                    <label>Database</label>
                    <select class="sel" value=${db} onChange=${evt => importDialog.value = { file, connId, db: evt.target.value }}>
                        <option value="">(none: the file chooses it with USE)</option>
                        ${dbNames.map(name => html`<option value=${name}>${name}</option>`)}
                    </select>
                </div>
            </div>
            <div class="field">
                <label class="check"><input type="checkbox" checked=${force} onChange=${evt => setForce(evt.target.checked)} /> Continue after errors (like mysql --force)</label>
            </div>
            <p class="modal-text">
                Every statement of the file runs on the real database, and there is no undo.
                If the file has its own <code>USE</code>, it replaces the database chosen here.
            </p>`}

        ${run && html`
            <div class="progress"><div class="progress-bar ${run.outcome ?? ''}" style="width:${percent}%"></div></div>
            <div class="import-stats">
                <span>${percent}%</span>
                <span>${fmtBytes(run.offset)} of ${fmtBytes(run.total)}</span>
                <span>${run.statements.toLocaleString()} statement(s)</span>
                <span>${run.affected.toLocaleString()} row(s) affected</span>
                <span>${(run.ms / 1000).toFixed(1)} s</span>
                <span class="muted">${[connName(connId), run.db].filter(Boolean).join(' / ')}</span>
            </div>
            ${run.outcome === 'done' && html`<div class="test-msg ${run.errorCount ? 'err' : 'ok'}">
                ${run.errorCount ? `Finished with ${run.errorCount.toLocaleString()} error(s)` : 'Finished without errors'}
            </div>`}
            ${run.message && html`<div class="test-msg import-msg ${run.outcome === 'failed' ? 'err' : ''}">${run.message}</div>`}
            ${run.errors.length > 0 && html`<div class="import-errors">
                ${run.errors.map(item => html`<div class="import-error">
                    <div><b>Line ${item.line.toLocaleString()}</b> ${item.error}</div>
                    <code>${shortSql(item.sql)}</code>
                </div>`)}
                ${run.errorCount > run.errors.length && html`<div class="muted">... and ${(run.errorCount - run.errors.length).toLocaleString()} more</div>`}
            </div>`}`}

        <div class="modal-actions">
            ${!run && html`
                <button class="btn" onClick=${pickImportFile}>Choose another file</button>
                <span class="spacer"></span>
                <button class="btn" onClick=${closeImport}>Cancel</button>
                <button class="btn btn-accent" disabled=${!connId} onClick=${() => startImport({ file, connId, db, force })}>Run the file</button>`}
            ${run?.running && html`<button class="btn btn-danger" disabled=${run.stopping}
                onClick=${() => importRun.value = { ...importRun.value, stopping: true }}>${run.stopping ? 'Stopping...' : 'Stop'}</button>`}
            ${run && !run.running && html`<button class="btn btn-accent" onClick=${closeImport}>Close</button>`}
        </div>
    </${Modal}>`;
}

// A file can be dropped anywhere on the page
function DropZone() {
    const [over, setOver] = useState(false);

    useEffect(() => {
        let   depth   = 0;   // dragenter and dragleave also fire for every child element
        const hasFile = evt => [...(evt.dataTransfer?.types ?? [])].includes('Files');

        function onEnter(evt) {
            if (!hasFile(evt)) return;
            evt.preventDefault();
            depth++;
            setOver(true);
        }
        function onOver(evt) {
            if (hasFile(evt)) evt.preventDefault();   // without this the browser opens the file
        }
        function onLeave(evt) {
            if (!hasFile(evt)) return;
            depth = Math.max(0, depth - 1);
            if (!depth) setOver(false);
        }
        function onDrop(evt) {
            if (!hasFile(evt)) return;
            evt.preventDefault();
            depth = 0;
            setOver(false);
            const files = evt.dataTransfer.files;
            if (files.length > 1) notify('Drop only one file', true);
            else if (files[0])    openImport(files[0]);
        }

        const handlers = { dragenter: onEnter, dragover: onOver, dragleave: onLeave, drop: onDrop };
        for (const [name, handler] of Object.entries(handlers)) window.addEventListener(name, handler);
        return () => {
            for (const [name, handler] of Object.entries(handlers)) window.removeEventListener(name, handler);
        };
    }, []);

    return over ? html`<div class="drop-zone"><div><${Icon} name="upload" size=32 /> Drop the .sql file to run it</div></div>` : null;
}

// --- LOGIN --------------------------------------------------------------------

function Login() {
    const [pass, setPass] = useState('');
    const [msg, setMsg]   = useState(null);
    const isFirst         = !authConfigured.value;

    async function doLogin(evt) {
        evt.preventDefault();
        setMsg(null);
        try {
            await api('login', { password: pass });
            authConfigured.value = true;
            authenticated.value  = true;
        } catch (err) { setMsg(err.message); }
    }

    return html`<div class="login-page">
        <form class="modal login" onSubmit=${doLogin}>
            <div class="brand">MyQuery</div>
            <div class="modal-text">
                ${isFirst
                    ? 'First start: the password you enter now becomes the master password (8 characters minimum).'
                    : 'Enter the master password.'}
            </div>
            <div class="field">
                <label>Password</label>
                <input type="password" value=${pass} onInput=${evt => setPass(evt.target.value)} autofocus
                    autocomplete=${isFirst ? 'new-password' : 'current-password'} />
            </div>
            ${msg && html`<div class="test-msg err">${msg}</div>`}
            <div class="modal-actions">
                <button class="btn btn-accent" type="submit">${isFirst ? 'Set password' : 'Enter'}</button>
            </div>
        </form>
    </div>`;
}

// --- APP ----------------------------------------------------------------------

function Header() {
    return html`<header class="header">
        <span class="brand">MyQuery</span>
        <span class="header-end">
            <button class="btn" onClick=${() => connMgrOpen.value = true} title="Manage connections"><${Icon} name="server" size=12 /> Connections</button>
            <button class="btn" onClick=${() => tokensOpen.value = true} title="REST API tokens"><${Icon} name="key" size=12 /> API tokens</button>
            <button class="icon-btn" onClick=${() => passwordOpen.value = true} title="Change the master password"><${Icon} name="lock" /></button>
            <button class="icon-btn" onClick=${doUpdate} title="Update from GitHub"><${Icon} name="update" /></button>
            <button class="icon-btn" onClick=${doLogout} title="Log out"><${Icon} name="logout" /></button>
        </span>
    </header>`;
}

function Workspace() {
    const tab = activeTab();
    return html`<div class="app">
        <${Header} />
        <div class="workspace">
            <${Sidebar} />
            <div class="vsplit" onPointerDown=${evt => startDrag(evt, 'x')}></div>
            <main class="main">
                <${TabsBar} />
                <${Toolbar} tab=${tab} />
                <div class="editor"><${Editor} tab=${tab} /></div>
                <div class="hsplit" onPointerDown=${evt => startDrag(evt, 'y')}></div>
                <${Results} tab=${tab} />
            </main>
        </div>
        ${connDialog.value   && html`<${ConnectionDialog} key=${connDialog.value.id ?? 'new'} />`}
        ${connMgrOpen.value  && !connDialog.value && html`<${ConnManagerDialog} />`}
        ${tokensOpen.value   && html`<${TokensDialog} />`}
        ${passwordOpen.value && html`<${PasswordDialog} />`}
        ${historyOpen.value  && html`<${HistoryDialog} />`}
        ${cellDialog.value   && html`<${CellDialog} />`}
        ${importDialog.value && html`<${ImportDialog} />`}
        <${DropZone} />
        <${Toast} />
    </div>`;
}

function App() {
    if (authenticated.value === null) return html`<div class="login-page muted">Loading...</div>`;
    if (!authenticated.value)         return html`<${Login} />`;
    return html`<${Workspace} />`;
}

// Connections are loaded every time the session starts
effect(() => { if (authenticated.value) loadConnections(); });

checkSession();
render(html`<${App} />`, document.getElementById('app'));
