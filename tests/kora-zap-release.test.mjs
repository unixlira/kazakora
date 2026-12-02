import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

for (const file of ['deploy-producao.yml', 'deploy-homolog.yml', 'testes.yml']) {
    test(`${file}: cada build normal é seguido por build contextual antes do próximo passo`, () => {
        const lines = fs.readFileSync(new URL(`../.github/workflows/${file}`, import.meta.url), 'utf8').split('\n');
        let builds = 0;
        for (let index = 0; index < lines.length; index++) {
            if (!/^\s+run: .*npm run build\s*$/.test(lines[index]) || lines[index].includes('KORA_ZAP_BUILD')) continue;
            builds++;
            const remaining = lines.slice(index + 1);
            const nextRun = remaining.find(line => /^\s+(run:|uses:)/.test(line));
            assert.match(nextRun || '', /run: KORA_ZAP_BUILD=1 npm run build$/, `build contextual ausente após ${lines[index]}`);
        }
        assert.ok(builds > 0);
    });
}

const nginxZap = fs.readFileSync(new URL('../deploy/producao/nginx-zap-app.conf', import.meta.url), 'utf8');
const assetPatterns = [...nginxZap.matchAll(/(?:^\s*~|^\s*location ~ )(?<pattern>\^\/kora-zap\/\S+)/gm)]
    .map(match => new RegExp(match.groups.pattern));

test('Nginx Kora Zap: map e location aceitam chunks Vite com pontos no nome', () => {
    assert.equal(assetPatterns.length, 2);
    for (const pattern of assetPatterns) {
        for (const path of [
            '/kora-zap/build/assets/runtime-core.esm-bundler-7GaGUWgj.js',
            '/kora-zap/build/assets/app-BlComyB6.js',
            '/kora-zap/build/assets/app-Drj1PmGC.css',
            '/kora-zap/build/assets/fa-solid-900-AbC.woff2',
            '/kora-zap/icons/icon-192.png',
        ]) assert.ok(pattern.test(path), path);
        for (const path of [
            '/kora-zap/build/assets/.secret.js',
            '/kora-zap/build/../secret.js',
            '/kora-zap/build/assets/index.php',
            '/kora-zap/build/assets/private.json',
            '/kora-zap/icons/',
            '/storage/file.js',
        ]) assert.equal(pattern.test(path), false, path);
    }
});

test('Nginx Kora Zap: barreiras de segredo/PHP precedem assets e front controller permanece interno', () => {
    const denyDotfiles = nginxZap.indexOf(String.raw`location ~ /\.`);
    const denyPhp = nginxZap.indexOf(String.raw`location ~* \.(`);
    const assets = nginxZap.indexOf('location ~ ^/kora-zap/');
    assert.ok(denyDotfiles >= 0 && assets > denyDotfiles);
    assert.ok(denyPhp >= 0 && assets > denyPhp);
    assert.match(nginxZap, /location = \/__zap_v5_front_controller \{\s*internal;/);
    assert.match(nginxZap, /try_files \$uri =404;/);
});
