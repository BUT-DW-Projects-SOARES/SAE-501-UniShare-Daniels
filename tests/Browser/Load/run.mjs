import { spawnSync, spawn } from 'node:child_process';
import { once } from 'node:events';

const origin = 'http://127.0.0.1:8137';
if (process.env.APP_PUBLIC_URL !== origin || process.env.CI) throw Error('Cible refusée.');
function php(...args) {
    return runPhp(30000, ...args);
}
function runPhp(timeout, ...args) {
    const result = spawnSync('php', ['Load/worker.php', 'verify', ...args], {
        encoding: 'utf8',
        timeout,
        killSignal: 'SIGKILL',
    });
    if (result.status !== 0) throw Error('Échec PHP : ' + args[0]);
    return result.stdout.trim();
}
const { users, date } = JSON.parse(php('prepare'));
const sessions = users.map((id) => ({ id, cookie: php('session', id) }));
if (new Set(users).size !== 80 || new Set(sessions.map((s) => s.cookie)).size !== 80)
    throw Error('Sessions invalides.');
const pages = [
    ['/calendrier?vue=jour&date=' + date, 'Calendrier'],
    ['/trajets', 'Mes trajets'],
    ['/statistiques', 'Statistiques'],
    ['/notifications', 'Notifications'],
];
const seen = new Set();
async function read({ id, cookie }, [path, title]) {
    const url = origin + path;
    const response = await fetch(url, { headers: { cookie }, redirect: 'manual', signal: AbortSignal.timeout(30000) });
    const html = await response.text();
    if (
        response.status !== 200 ||
        response.url !== url ||
        !response.headers.get('content-type')?.startsWith('text/html')
    )
        throw Error('HTTP ' + response.status);
    if (!html.includes('data-account-id="' + id + '"')) throw Error('Compte incorrect');
    if (html.match(/<h1\b[^>]*>\s*([^<]+?)\s*<\/h1>/)?.[1] !== title) throw Error('Page incorrecte ' + title);
    if (
        title === 'Calendrier' &&
        (html.match(/id="week-range">\s*<time datetime="([^"]+)"/)?.[1] !== date ||
            !/id="date-options">\s*<summary>\s*Jour\s/.test(html))
    )
        throw Error('Jour incorrect');
    const nonce = response.headers.get('content-security-policy')?.match(/script-src [^;]*'nonce-([\w+/=]+)'/)?.[1];
    const scripts = html.match(/<script\b[^>]*>/g);
    if (!nonce || seen.has(nonce) || !scripts?.every((tag) => tag.includes('nonce="' + nonce + '"')))
        throw Error('Nonce incorrect');
    seen.add(nonce);
}
async function measure(label, count, mixed) {
    const times = [];
    let errors = 0;
    for (let i = 0; i < count; i++) {
        const results = await Promise.allSettled(
            sessions.map(async (session, index) => {
                const start = performance.now();
                try {
                    await read(session, pages[mixed ? (i + index) % 4 : 0]);
                } finally {
                    times.push(performance.now() - start);
                }
            }),
        );
        const failed = results.filter((r) => r.status === 'rejected');
        errors += failed.length;
        if (errors || (i + 1) % 50 === 0) console.log(label, i + 1, 'vagues', failed[0]?.reason.message ?? '');
        if (errors) break;
    }
    times.sort((a, b) => a - b);
    console.log(label, {
        lectures: times.length,
        erreurs: errors,
        mediane_ms: (times[times.length / 2 - 1] + times[times.length / 2]) / 2,
        p95_ms: times[Math.ceil(times.length * 0.95) - 1],
        max_ms: times.at(-1),
    });
    if (errors) throw Error('Lecture invalide.');
}
await measure('Chauffe', 1, true);
await measure('Calendrier', 100, false);
await measure('Mixte', 300, true);

async function race(trip, passengers) {
    const deadline = performance.now() + 30000;
    const workers = [];
    let stopped = false;
    const stop = () => {
        stopped = true;
        for (const { child } of workers) child.kill('SIGKILL');
    };
    const timeout = setTimeout(stop, 30000);
    process.once('SIGINT', stop);
    process.once('SIGTERM', stop);
    try {
        for (const passenger of passengers) {
            const child = spawn('php', ['Load/worker.php', 'verify', 'reserve', passenger, trip], {
                stdio: ['pipe', 'pipe', 'ignore'],
            });
            child.stdin.on('error', () => child.kill('SIGKILL'));
            const done = once(child, 'close').then(
                ([status]) => status,
                () => null,
            );
            const ready = Promise.race([
                once(child.stdout, 'data').then(([data]) => data.toString() === 'ready\n'),
                done.then(() => false),
            ]);
            workers.push({ child, ready, done, passenger });
        }
        const ready = await Promise.all(workers.map((w) => w.ready));
        if (stopped || performance.now() >= deadline || !ready.every(Boolean)) throw Error('Barrière incomplète.');
        for (const { child } of workers) child.stdin.end('go\n');
        const results = await Promise.all(workers.map((w) => w.done));
        if (results.filter((r) => r === 0).length !== 1 || results.filter((r) => r === 2).length !== 19)
            throw Error('Résultats de réservation inattendus.');
        const remaining = Math.floor(deadline - performance.now());
        if (stopped || remaining <= 0) throw Error('Délai de réservation dépassé.');
        runPhp(remaining, 'check', trip, workers[results.indexOf(0)].passenger);
        if (performance.now() >= deadline) throw Error('Délai de réservation dépassé.');
        console.log('Trajet', trip, '- 1 réservation active, 19 refus de capacité.');
    } finally {
        clearTimeout(timeout);
        process.off('SIGINT', stop);
        process.off('SIGTERM', stop);
        stop();
        await Promise.all(workers.map((w) => w.done));
    }
}
// Un passager déjà retenu doit rester disponible pour la vague suivante.
const departure = new Date(date);
for (const driver of users.slice(16, 21)) {
    departure.setUTCDate(departure.getUTCDate() + 1);
    await race(php('trip', driver, departure.toISOString().slice(0, 10)), users.slice(40, 60));
}
