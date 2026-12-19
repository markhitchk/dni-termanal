const fs = require('fs');
const path = require('path');

const pairs = [
  ['public/src/js/script.js', 'public/dist/app.js'],
  ['public/src/js/presence.js', 'public/dist/presence.js'],
  ['public/src/js/terminal-session-guard.js', 'public/dist/terminal-session-guard.js'],
  ['public/src/js/terminal-error-modal.js', 'public/dist/terminal-error-modal.js'],
  ['public/src/js/terminal-developer-login.js', 'public/dist/terminal-developer-login.js'],
  ['public/src/js/terminal-help-cleanup.js', 'public/dist/terminal-help-cleanup.js'],
  ['public/src/js/session-expiry.js', 'public/dist/session-expiry.js'],
  ['public/src/js/citizen-access.js', 'public/dist/citizen-access.js'],
  ['public/src/js/citizen-links.js', 'public/dist/citizen-links.js'],
  ['public/src/js/mail.js', 'public/dist/mail.js'],
  ['public/src/js/mail-ux.js', 'public/dist/mail-ux.js'],
  ['public/src/js/mail-organizer.js', 'public/dist/mail-organizer.js'],
  ['public/src/js/mail-compose-v2.js', 'public/dist/mail-compose-v2.js'],
  ['public/src/js/mail-recipient-dropdown.js', 'public/dist/mail-recipient-dropdown.js'],
  ['public/src/js/mail-controls.js', 'public/dist/mail-controls.js'],
  ['public/src/js/mail-profile-pics.js', 'public/dist/mail-profile-pics.js'],
  ['public/src/js/mail-state-guard.js', 'public/dist/mail-state-guard.js'],
  ['public/src/js/mail-address-client.js', 'public/dist/mail-address-client.js'],
  ['public/src/js/mail-upload-button.js', 'public/dist/mail-upload-button.js'],
  ['public/src/js/mail-attachment-preview.js', 'public/dist/mail-attachment-preview.js'],
  ['public/src/js/mail-preview-redirect.js', 'public/dist/mail-preview-redirect.js'],
  ['public/src/js/mail/mail-realtime.js', 'public/dist/mail-realtime.js'],
  ['public/src/js/mail-priority-live.js', 'public/dist/mail-priority-live.js'],
  ['public/src/js/access.js', 'public/dist/access.js'],
  ['public/src/js/document-terminal.js', 'public/dist/document-terminal.js'],
  ['public/src/js/documents-workflow.js', 'public/dist/documents-workflow.js'],
  ['public/src/js/clearance-admin.js', 'public/dist/clearance-admin.js'],
  ['public/src/js/operational-admin.js', 'public/dist/operational-admin.js'],
  ['public/src/js/star-comms-api.js', 'public/dist/star-comms-api.js'],
  ['public/src/js/comms-provider.js', 'public/dist/comms-provider.js'],
  ['public/src/js/communication/comms-resilience-ui.js', 'public/dist/comms-resilience-ui.js'],
  ['public/src/js/authz.js', 'public/dist/authz.js'],
  ['public/src/js/dashboard.js', 'public/dist/dashboard.js'],
  ['public/src/js/discord-role-names.js', 'public/dist/discord-role-names.js'],
  ['public/src/js/ranks-data.js', 'public/dist/ranks-data.js'],
  ['public/src/js/ranks.js', 'public/dist/ranks.js'],
  ['public/src/js/services.js', 'public/dist/services.js'],
  ['public/src/js/system-effects.js', 'public/dist/system-effects.js'],
  ['public/src/js/sectors-bootstrap.js', 'public/dist/sectors-bootstrap.js'],
  ['public/src/js/sectors/sectors-home-base.js', 'public/dist/sectors-home-base.js'],
  ['public/src/js/sectors/sectors-command-workflows.js', 'public/dist/sectors-command-workflows.js'],
  ['public/src/js/sectors/sectors-strategic-layout.js', 'public/dist/sectors-strategic-layout.js'],
  ['public/src/js/sectors-admin.js', 'public/dist/sectors-admin.js'],
  ['public/src/js/admin.js', 'public/dist/admin.js'],
  ['public/src/js/admin-citizens.js', 'public/dist/admin-citizens.js'],
  ['public/src/js/admin-mail-address-editor.js', 'public/dist/admin-mail-address-editor.js'],
  ['public/src/js/admin-role-prefill.js', 'public/dist/admin-role-prefill.js'],
  ['public/src/js/admin-controls.js', 'public/dist/admin-controls.js'],
  ['public/src/js/sectors.js', 'public/dist/sectors.js'],
  ['public/src/js/sectors-data.js', 'public/dist/sectors-data.js'],
  ['public/src/js/sectors-store.js', 'public/dist/sectors-store.js'],
  ['public/src/js/sectors-api.js', 'public/dist/sectors-api.js'],
  ['public/src/js/routing.js', 'public/dist/routing.js'],
  ['public/src/js/bounty.js', 'public/dist/bounty.js'],
  ['public/src/js/bounty-unified-view.js', 'public/dist/bounty-unified-view.js'],
  ['public/src/js/error-route-recovery.js', 'public/dist/error-route-recovery.js'],
  ['public/src/js/core/mobile-navigation.js', 'public/dist/mobile-navigation.js'],
  ['public/src/css/style.css', 'public/dist/style.css'],
  ['public/src/css/responsive.css', 'public/dist/responsive.css'],
  ['public/src/css/mobile-large.css', 'public/dist/mobile-large.css'],
  ['public/src/css/mobile-fit.css', 'public/dist/mobile-fit.css'],
  ['public/src/css/mobile-readable.css', 'public/dist/mobile-readable.css'],
  ['public/src/css/mobile-universal.css', 'public/dist/mobile-universal.css'],
  ['public/src/css/core/mobile-tablet.css', 'public/dist/mobile-tablet.css'],
  ['public/src/css/modules.css', 'public/dist/modules.css'],
  ['public/src/css/polish.css', 'public/dist/polish.css'],
  ['public/src/css/documents-workflow.css', 'public/dist/documents-workflow.css'],
  ['public/src/css/bounty.css', 'public/dist/bounty.css'],
  ['public/src/css/bounty-desktop.css', 'public/dist/bounty-desktop.css'],
  ['public/src/css/bounty-tablet.css', 'public/dist/bounty-tablet.css'],
  ['public/src/css/bounty-mobile.css', 'public/dist/bounty-mobile.css'],
  ['public/src/css/ranks.css', 'public/dist/ranks.css'],
  ['public/src/css/desktop-source.css', 'public/dist/desktop-source.css'],
  ['public/src/css/mail.css', 'public/dist/mail.css'],
  ['public/src/css/mail-ux.css', 'public/dist/mail-ux.css'],
  ['public/src/css/mail/mail-live.css', 'public/dist/mail-live.css'],
  ['public/src/css/dni.css', 'public/dist/dni.css'],
  ['public/src/css/sectors.css', 'public/dist/sectors.css'],
  ['public/src/css/sectors-theme.css', 'public/dist/sectors-theme.css'],
  ['public/src/css/sectors-mobile-fit.css', 'public/dist/sectors-mobile-fit.css'],
  ['public/src/css/sectors-readable.css', 'public/dist/sectors-readable.css']
];

const spaRoutes = ['terminal', 'dashboard', 'ranks', 'docs', 'documents', 'services', 'services/dispatch', 'communication', 'sectors', 'mail', 'bounty', 'bountyboard', 'admin'];

fs.mkdirSync('public/dist', { recursive: true });
for (const [from, to] of pairs) fs.copyFileSync(path.resolve(from), path.resolve(to));

const cacheKey = String(process.env.GITHUB_SHA || 'local').slice(0, 12);

// authz.js lazy-loads the Admin controls. Rewrite that dependency to the same
// production cache key as the rest of the bundle so newly shipped Admin UI
// (including DNI Mail address controls) cannot remain stuck on an older build.
const authzDistPath = path.resolve('public/dist/authz.js');
let authzDist = fs.readFileSync(authzDistPath, 'utf8');
authzDist = authzDist.replace(
  /admin-controls\.js\?v=[^'"`]+/g,
  `admin-controls.js?v=${cacheKey}`
);
fs.writeFileSync(authzDistPath, authzDist, 'utf8');

// mail-ux.js is the entrypoint for the complete Mail client. Stamp every static
// child import with this deployment's cache key so phones cannot combine a new
// shell with an older core reader, recipient client, uploader, or profile code.
const mailUxDistPath = path.resolve('public/dist/mail-ux.js');
let mailUxDist = fs.readFileSync(mailUxDistPath, 'utf8');
mailUxDist = mailUxDist.replace(
  /(mail(?:-address-client|-upload-button|-profile-pics)?\.js)\?v=[^'"`]+/g,
  (_match, moduleName) => `${moduleName}?v=${cacheKey}`
);
fs.writeFileSync(mailUxDistPath, mailUxDist, 'utf8');

fs.appendFileSync(
  path.resolve('public/dist/app.js'),
  `\nvoid import('./terminal-error-modal.js?v=${cacheKey}').then(() => import('./terminal-session-guard.js?v=${cacheKey}')).catch(error => console.error('DNI Terminal lock dialog/session guard failed', error));\n` +
  `void import('./terminal-help-cleanup.js?v=${cacheKey}').catch(error => console.error('DNI Terminal help cleanup failed', error));\n` +
  `void import('./system-effects.js?v=${cacheKey}').catch(error => console.error('DNI system effects failed', error));\n` +
  `void import('./dashboard.js?v=${cacheKey}').catch(error => console.error('DNI Dashboard failed', error));\n` +
  `void import('./discord-role-names.js?v=${cacheKey}').catch(error => console.error('DNI Discord role labels failed', error));\n` +
  `void import('./ranks.js?v=${cacheKey}').catch(error => console.error('DNI Ranks failed', error));\n` +
  `void import('./documents-workflow.js?v=${cacheKey}').catch(error => console.error('DNI Documents browser/admin workflow failed', error));\n` +
  `void import('./services.js?v=${cacheKey}').catch(error => console.error('DNI Services failed', error));\n` +
  `void import('./mail-controls.js?v=${cacheKey}').then(() => import('./mail-ux.js?v=${cacheKey}')).then(() => import('./mail-organizer.js?v=${cacheKey}')).then(() => import('./mail-compose-v2.js?v=${cacheKey}')).then(() => import('./mail-recipient-dropdown.js?v=${cacheKey}')).then(() => import('./mail-realtime.js?v=${cacheKey}')).then(() => import('./mail-priority-live.js?v=${cacheKey}')).catch(error => console.error('DNI Mail controls/gate/organizer/compose/recipient-dropdown/realtime UX failed', error));\n` +
  `void import('./mail-state-guard.js?v=${cacheKey}').catch(error => console.error('DNI Mail authorization state guard failed', error));\n` +
  `void import('./mail-attachment-preview.js?v=${cacheKey}').catch(error => console.error('DNI Mail attachment previews failed', error));\n` +
  `void import('./comms-resilience-ui.js?v=${cacheKey}').catch(error => console.error('DNI Communication resilience UI failed', error));\n` +
  `void import('./sectors-bootstrap.js?v=${cacheKey}').catch(error => console.error('DNI Sectors bootstrap failed', error));\n` +
  `void import('./admin.js?v=${cacheKey}').catch(error => console.error('DNI Admin failed', error));\n` +
  `void import('./admin-role-prefill.js?v=${cacheKey}').catch(error => console.error('DNI Admin Discord role prefill failed', error));\n` +
  `void import('./routing.js?v=${cacheKey}').catch(error => console.error('DNI routing bootstrap failed', error));\n` +
  `void import('./bounty.js?v=${cacheKey}').catch(error => console.error('DNI Bounty Network failed', error));\n`
);

const indexPath = path.resolve('public/index.html');
// Generate the public entrypoint from the tracked source on every build.
let html = fs.readFileSync(path.resolve('public/src/html/index.html'), 'utf8');
if (/<base\s+href=/i.test(html)) {
  html = html.replace(/<base\s+href=["'][^"']*["']\s*\/?\s*>/i, '<base href="/">');
} else {
  html = html.replace(/(<meta\s+name=["']viewport["'][^>]*>)/i, '$1\n  <base href="/">');
}

const versionedAssets = [
  'dist/authz.js', 'dist/app.js', 'dist/mail.js', 'dist/mail-organizer.js', 'dist/mail-compose-v2.js', 'dist/mail-recipient-dropdown.js',
  'dist/mobile-navigation.js', 'dist/style.css', 'dist/responsive.css', 'dist/mobile-large.css', 'dist/mobile-fit.css', 'dist/mobile-readable.css',
  'dist/mobile-tablet.css', 'dist/modules.css', 'dist/polish.css', 'dist/documents-workflow.css', 'dist/bounty.css', 'dist/bounty-desktop.css', 'dist/bounty-tablet.css', 'dist/bounty-mobile.css', 'dist/desktop-source.css', 'src/js/page-loader.js', 'src/js/core/unified-contract-view.js'
];
for (const asset of versionedAssets) {
  const escaped = asset.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  html = html.replace(new RegExp(`${escaped}(?:\\?v[^\"']*)?`), `${asset}?v=${cacheKey}`);
}
const staticMeta = Object.freeze({
  terminal: ['DNI Terminal | Dreadnought Imperium', 'Dreadnought Imperium database network for sectors, records, communications, services, and operations.'],
  dashboard: ['DNI Dashboard | Dreadnought Imperium', 'Dreadnought Imperium personnel, network status, assignments, and operational overview.'],
  ranks: ['DNI Ranks | Dreadnought Imperium', 'Dreadnought Imperium rank structure and personnel directory.'],
  docs: ['DNI Records | Dreadnought Imperium', 'Dreadnought Imperium records and document network. Access-controlled records remain private.'],
  documents: ['DNI Records | Dreadnought Imperium', 'Dreadnought Imperium records and document network. Access-controlled records remain private.'],
  services: ['DNI Services | Dreadnought Imperium', 'Dreadnought Imperium service dispatch and support network.'],
  'services/dispatch': ['DNI Service Dispatch | Dreadnought Imperium', 'Dreadnought Imperium service dispatch and active service-request network.'],
  communication: ['DNI Communications | Dreadnought Imperium', 'Dreadnought Imperium communications and command-network status.'],
  sectors: ['DNI Sectors | Dreadnought Imperium', 'Dreadnought Imperium sector, fleet, asset, and personnel deployment network.'],
  mail: ['DNI Mail | Dreadnought Imperium', 'Secure Dreadnought Imperium internal messaging. Message contents are never exposed in public previews.'],
  bounty: ['DNI Bounty Board | Dreadnought Imperium', 'Dreadnought Imperium Bounty Network: active public bounty records and organization-issued contracts.'],
  bountyboard: ['DNI Bounty Board | Dreadnought Imperium', 'Dreadnought Imperium Bounty Network: active public bounty records and organization-issued contracts.'],
  admin: ['DNI Administration | Dreadnought Imperium', 'Restricted Dreadnought Imperium administration interface. Administrative data is not exposed publicly.'],
  operations: ['DNI Operations | Dreadnought Imperium', 'Dreadnought Imperium operations network. Restricted operational details are not exposed in public previews.']
});

function staticRouteHtml(source, route) {
  const [title, description] = staticMeta[route] || staticMeta.terminal;
  const canonicalRoute = route === 'terminal' ? '/terminal' : `/${route}`;
  const canonical = `https://www.dreadnoughtimperium.org${canonicalRoute}`;
  const image = 'https://www.dreadnoughtimperium.org/src/images/dni-helmet.png';
  let output = source.replace(/<title>.*?<\/title>/is, `<title>${title}</title>`);
  output = output.replace(
    /<meta\s+name=["']description["'][^>]*>/i,
    `<meta name="description" content="${description}">
  <meta name="dni-static-meta" content="build-fallback">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="Dreadnought Imperium">
  <meta property="og:title" content="${title}">
  <meta property="og:description" content="${description}">
  <meta property="og:url" content="${canonical}">
  <meta property="og:image" content="${image}">
  <meta property="og:image:alt" content="Dreadnought Imperium">
  <meta name="twitter:card" content="summary">
  <meta name="twitter:title" content="${title}">
  <meta name="twitter:description" content="${description}">
  <meta name="twitter:image" content="${image}">
  <link rel="canonical" href="${canonical}">`
  );
  return output;
}

fs.writeFileSync(indexPath, staticRouteHtml(html, 'terminal'), 'utf8');

for (const route of spaRoutes) {
  const routeDir = path.resolve('public', route);
  fs.mkdirSync(routeDir, { recursive: true });
  fs.writeFileSync(path.join(routeDir, 'index.html'), staticRouteHtml(html, route), 'utf8');
}

console.log(`DNI production bundle rebuilt with terminal session tabs, organized terminal help, startup/auth-locked DNI Mail access, direct /mail routing, repaired mail authorization state handling, attachment previews for legacy and current CDN messages, bounded DNI Mail realtime/typing presence, dedicated Support and System Message folders, persisted support-route mailbox metadata, permission-gated sendall@dni.org and sendall@citizen.dni.org broadcasts, safe browser notifications, grouped To/CC/BCC delivery, Sent mailbox UI, @user compose mentions, original-style organized recipient autofill dropdown for Support/DNI Members/Citizens, responsive phone/tablet mail layout, system boot transitions, named Discord role sync, full DNI Ranks directory, a clearance-filtered /docs classified-record browser, Officer/ISB document editing inside /admin, secure DNI Mail, sender block/mute controls, functional mail loading/authentication gate, personnel clearance administration, Discord role personnel prefills, operational classification, clearance-filtered modules, physical SPA routes including /services/dispatch, guarded DNI Admin, bundled Admin controls, source-derived desktop workstation layout, resilient primary/Owner Communication API health, server-side Star Comms, secure Sectors home-base, commander, asset-assignment, and personnel-assignment workflows, plus collision-free strategic layout (cache key ${cacheKey}).`);
