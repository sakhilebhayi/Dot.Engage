// EA-6 keyboard walk: Tab through the screens an invited person uses (invitation, agreement, signing, meeting room) and
// the owner's desk. Every stop must be visible, have a name, and show a focus ring. Exit 1 on any problem.
// Same setup as qa.e2e.mjs (see README.txt).
import { launch, BASE, login, php, latestJoinLink, joinWithCode } from './lib.mjs';

const REF = process.env.E2E_REF || 'ENG-2026-00001';
const browser = await launch();
let problems = 0;

async function walk(page, label, url, maxStops = 60) {
    await page.goto(BASE + url, { waitUntil: 'networkidle' });
    await page.mouse.click(1, 1);
    const seen = [];
    for (let i = 0; i < maxStops; i++) {
        await page.keyboard.press('Tab');
        const info = await page.evaluate(() => {
            const el = document.activeElement;
            if (!el || el === document.body) return null;
            const r = el.getBoundingClientRect();
            const cs = getComputedStyle(el);
            const ring = (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) || (cs.boxShadow && cs.boxShadow !== 'none');
            const name = (el.getAttribute('aria-label') || el.innerText || el.value || el.getAttribute('title') || el.getAttribute('alt') || (el.labels && el.labels[0]?.innerText) || '').trim();
            return { tag: el.tagName.toLowerCase(), name: name.slice(0, 40), visible: r.width > 0 && r.height > 0, ring, key: el.outerHTML.slice(0, 80) };
        });
        if (!info) break;
        if (seen.includes(info.key)) break; // wrapped round
        seen.push(info.key);
        const bad = [];
        if (!info.visible) bad.push('invisible');
        if (!info.name) bad.push('no name');
        if (!info.ring) bad.push('no focus ring');
        if (bad.length) { problems++; console.log(`  ${label}: stop ${i + 1} <${info.tag}> "${info.name}" ${bad.join(', ')} :: ${info.key}`); }
    }
    console.log(`${label}: ${seen.length} stops`);
}

try {
    const roomKey = php(`$e = App\\Models\\Engagement::withoutGlobalScopes()->where('reference', '${REF}')->first(); echo App\\Models\\Meeting::firstOrCreate(['engagement_id' => $e->id, 'title' => 'QA room'], ['kind' => 'instant', 'status' => 'live', 'provider' => 'native', 'room_key' => Illuminate\\Support\\Str::random(32), 'scheduled_for' => now(), 'duration_minutes' => 45])->room_key;`).split('\n').pop();
    const owner = await (await browser.newContext()).newPage();
    await login(owner, 'owner@demo.test');
    await walk(owner, 'owner desk', '/dashboard');
    await walk(owner, 'owner agreement', `/e/${REF}`);

    php(`$e = App\\Models\\Engagement::withoutGlobalScopes()->where('reference', '${REF}')->first(); $p = $e->participants()->where('email', 'thandi@karoofresh.example')->first(); app(App\\Services\\Engage\\EngagementService::class)->resendInvitation($e, $p, App\\Support\\Engage\\Actor::system('qa'), 'QA'); $p->forceFill(['otp_sent_at' => null])->save();`); // the page sweep asked this address for a code moments ago; clear the resend wait so this walk gets its own code
    const invite = await latestJoinLink();
    const guest = await (await browser.newContext()).newPage();
    await walk(guest, 'invitation', invite.replace(BASE, ''));
    await joinWithCode(guest, invite, 'thandi@karoofresh.example');
    await walk(guest, 'invited agreement', `/e/${REF}`);
    await walk(guest, 'invited signing', `/e/${REF}/signing`);
    await walk(guest, 'invited meeting room', `/meetings/${roomKey}`);
} finally {
    await browser.close();
}
console.log(problems ? `${problems} keyboard problems` : 'Keyboard walk clean');
process.exit(problems ? 1 : 0);
