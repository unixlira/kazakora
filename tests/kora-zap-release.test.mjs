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
