const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

// Dokploy serves the app with Nginx, which ignores .htaccess: nginx.template.conf must deny the same paths.
const root = path.join(__dirname, '..');
const template = fs.readFileSync(path.join(root, 'nginx.template.conf'), 'utf8');
const locations = [...template.matchAll(/location\s+(~\*?)\s+(\S+)\s*\{([^}]*)\}/g)]
    .map(match => ({ index: match.index, regex: new RegExp(match[2], match[1] === '~*' ? 'i' : ''), body: match[3] }));
const phpIndex = locations.findIndex(location => location.body.includes('fastcgi_pass'));
assert.ok(phpIndex > 0, 'La plantilla debe conservar la ubicación PHP de Nixpacks.');
// Nginx uses the first matching regex location: denials must come before the PHP handler.
const denials = locations.slice(0, phpIndex).filter(location => /\b(?:deny all|return 40[34])\b/.test(location.body));
const blocked = uri => denials.some(location => location.regex.test(uri));

const protectedDirs = [];
const walk = dir => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        if (['.git', 'node_modules', 'vendor'].includes(entry.name)) continue;
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) walk(full);
        else if (entry.name === '.htaccess' && dir !== root && /Require all denied/.test(fs.readFileSync(full, 'utf8'))) protectedDirs.push(path.relative(root, dir).split(path.sep).join('/'));
    }
};
walk(root);
assert.ok(protectedDirs.includes('php/uploads'), 'No se encontraron los .htaccess de referencia.');
for (const dir of protectedDirs) {
    for (const uri of [`/${dir}/`, `/${dir}/x.php`, `/${dir}/x.json`, `/${dir.toUpperCase()}/x.php`]) assert.ok(blocked(uri), `Nginx no protege ${uri} (${dir}/.htaccess lo deniega).`);
}

const rootRules = fs.readFileSync(path.join(root, '.htaccess'), 'utf8');
const rootDirs = rootRules.match(/RewriteRule \^\(\?:([^)]*)\)/)[1].split('|').map(dir => dir.replace(/\\/g, ''));
for (const dir of rootDirs) assert.ok(blocked(`/${dir}/x.php`), `Nginx no protege /${dir}/ (bloqueado en .htaccess).`);
const rootExtensions = rootRules.match(/\\\.\(\?:([^)]*)\)\$/)[1].split('|');
for (const ext of rootExtensions) assert.ok(blocked(`/archivo.${ext}`) && blocked(`/modules/x/archivo.${ext}`), `Nginx sirve archivos .${ext}.`);
for (const uri of ['/work/captura.png', '/scripts/start-dokploy.sh', '/vendor/autoload.php', '/AGENTS.md', '/composer.lock', '/nixpacks.toml', '/.env.example']) assert.ok(blocked(uri), `Nginx sirve ${uri}.`);
for (const uri of ['/login.php', '/index.php', '/modules/ventas/index.php', '/css/app.css', '/js/app.js', '/img/konta-mark.svg', '/.well-known/acme-challenge/x']) assert.ok(!blocked(uri), `Nginx bloquea una ruta pública: ${uri}.`);

console.log(`PASS: nginx.template.conf replica ${protectedDirs.length} .htaccess de carpetas y las reglas raíz antes de PHP, sin bloquear rutas públicas.`);
