/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Records the demonstration video of iteration 1 (D3, D5, D2) against a running Nextcloud with
// archiefmeta, MinIO with Object Lock and the resolver, as set up by .github/workflows/demo-video.yml.
// Every command shown in a terminal panel is really run here; its real output is shown, with the
// secrets in $MASK replaced. Writes video/raw/*.webm, video/chapters.txt and a few stills.

import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import path from 'node:path'

const require = createRequire(import.meta.url)
const { chromium } = require(process.env.PLAYWRIGHT || 'playwright')

const NC = process.env.NC_URL || 'http://127.0.0.1:8080'
const USER = process.env.NC_USER || 'admin'
const PASS = process.env.NC_PASS
const NC_ROOT = process.env.NC_ROOT
const RESOLVER = process.env.RESOLVER_URL || 'http://127.0.0.1:8090'
const S3 = 'http://127.0.0.1:9000'
const OUT = process.env.OUT || path.resolve('video')
const MASK = (process.env.MASK || '').split(/\s+/).filter(Boolean)
const RUNS = (() => {
	try {
		return readFileSync(process.env.ACCEPTANCE_RUNS, 'utf8').split('\n').filter(Boolean)
	} catch {
		return []
	}
})()
const SIZE = { width: 1920, height: 1080 }
const DAV = `${NC}/remote.php/dav/files/${USER}`
const UNTIL = '2031-03-01T00:00:00Z'
// The Files action is "Verwijderen" or "Bestand verwijderen" (NC 35), "Delete" or "Delete file" in English.
const DELETE_ITEM = /(^|\s)(verwijderen|delete)( file)?$/i

mkdirSync(path.join(OUT, 'raw'), { recursive: true })

// ---------- shell helpers (really run, output masked) ----------

const mask = (text) => MASK.reduce((t, secret) => t.split(secret).join('••••••'), String(text))
function run(cmd, args, { allowFail = false } = {}) {
	try {
		return execFileSync(cmd, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim()
	} catch (error) {
		if (!allowFail) {
			throw error
		}
		return `${error.stdout || ''}${error.stderr || ''}`.trim()
	}
}
const occ = (...args) => run('php', [`${NC_ROOT}/occ`, ...args], { allowFail: true })
const s3api = (...args) => run('aws', ['--endpoint-url', S3, 's3api', ...args], { allowFail: true })
function dav(method, file, extra = []) {
	const out = run('curl', ['-s', '-w', '\n%{http_code}', '-u', `${USER}:${PASS}`, '-X', method, ...extra, `${DAV}/${encodeURI(file)}`], { allowFail: true })
	const lines = out.split('\n')
	const status = lines.pop()
	return { status, body: lines.join('\n') }
}
const upload = (file, text) => dav('PUT', file, ['--data-binary', text])
const mkcol = (dir) => dav('MKCOL', dir)
function fileId(file) {
	const { status, body } = dav('PROPFIND', file, ['-H', 'Depth: 0', '--data', '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>'])
	const id = (body.match(/fileid>(\d+)</) || [])[1]
	if (!id) {
		console.log(`fileId(${file}) failed: HTTP ${status} ${body.slice(0, 400)}`)
	}
	return id
}
function recordId(file) {
	try {
		const json = JSON.parse(occ('archiefmeta:show', '--json', `${USER}/files/${file}`))
		const field = json.fields['identificatie-record-id']
		return field ? field.values[0] : ''
	} catch {
		return ''
	}
}
const davMessage = (body) => (body.match(/<s:message>([\s\S]*?)<\/s:message>/) || [])[1] || ''
const versions = (bucket, key) => s3api('list-object-versions', '--bucket', bucket, '--prefix', key, '--query', `{Versies: Versions[?Key==\`${key}\`].{VersionId: VersionId, IsLatest: IsLatest}, DeleteMarkers: DeleteMarkers[?Key==\`${key}\`].VersionId}`, '--output', 'yaml')
function logLines(pattern, count = 2) {
	try {
		return readFileSync(`${NC_ROOT}/data/nextcloud.log`, 'utf8').split('\n')
			.filter((l) => l.includes(`archiefmeta ${pattern}`))
			.map((l) => {
				try {
					return JSON.parse(l).message
				} catch {
					return ''
				}
			})
			.filter(Boolean)
			.slice(-count)
			.join('\n')
	} catch {
		return ''
	}
}

// ---------- page overlays ----------

const OVERLAY_CSS = `
#demo-caption { position: fixed; left: 50%; bottom: 48px; transform: translateX(-50%); max-width: 1500px;
  background: rgba(0, 0, 0, .82); color: #fff; font: 600 30px/1.35 system-ui, sans-serif; padding: 16px 28px;
  border-radius: 10px; z-index: 2147483646; text-align: center; pointer-events: none; }
#demo-terminal { position: fixed; right: 40px; top: 90px; width: 1060px; max-height: 760px; overflow: hidden;
  background: #111827; color: #e5e7eb; font: 19px/1.45 ui-monospace, 'DejaVu Sans Mono', monospace;
  border-radius: 12px; box-shadow: 0 20px 60px rgba(0,0,0,.5); z-index: 2147483645; pointer-events: none; }
#demo-terminal .bar { background: #1f2937; padding: 10px 16px; color: #9ca3af; font-size: 16px; }
#demo-terminal pre { margin: 0; padding: 16px 20px; white-space: pre-wrap; word-break: break-all; }
#demo-terminal .cmd { color: #93c5fd; }
#demo-card { position: fixed; inset: 0; background: #0b1f4d; color: #fff; z-index: 2147483647; display: flex;
  flex-direction: column; justify-content: center; padding: 0 160px; font: 34px/1.5 system-ui, sans-serif; }
#demo-card h1 { font-size: 72px; margin: 0 0 24px; }
#demo-card p { margin: 6px 0; }
#demo-card ul { margin: 12px 0; padding-left: 36px; }
#demo-card small { color: #c7d2fe; font-size: 26px; }
.demo-highlight { outline: 4px solid #f97316 !important; outline-offset: 4px; border-radius: 6px; }
`

let page
let started = 0
let currentCaption = ''
const chapters = []
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

async function ensureStyle() {
	await page.evaluate((css) => {
		if (!document.getElementById('demo-style')) {
			const style = document.createElement('style')
			style.id = 'demo-style'
			style.textContent = css
			document.head.appendChild(style)
		}
	}, OVERLAY_CSS)
}
async function caption(text, hold = 0) {
	currentCaption = text
	await ensureStyle()
	await page.evaluate((t) => {
		let el = document.getElementById('demo-caption')
		if (!t) {
			el?.remove()
			return
		}
		if (!el) {
			el = document.createElement('div')
			el.id = 'demo-caption'
			document.body.appendChild(el)
		}
		el.textContent = t
	}, text)
	if (hold) {
		await sleep(hold)
	}
}
async function terminal(title, entries, hold = 4000) {
	await ensureStyle()
	const html = entries.map(([cmd, out]) => `<span class="cmd">$ ${esc(mask(cmd))}</span>\n${esc(mask(out))}`).join('\n\n')
	await page.evaluate(({ title, html }) => {
		document.getElementById('demo-terminal')?.remove()
		const el = document.createElement('div')
		el.id = 'demo-terminal'
		el.innerHTML = `<div class="bar">${title}</div><pre>${html}</pre>`
		document.body.appendChild(el)
	}, { title: esc(title), html })
	await sleep(hold)
}
async function closeTerminal() {
	await page.evaluate(() => document.getElementById('demo-terminal')?.remove())
}
async function card(html, hold) {
	await ensureStyle()
	await page.evaluate((h) => {
		document.getElementById('demo-card')?.remove()
		const el = document.createElement('div')
		el.id = 'demo-card'
		el.innerHTML = h
		document.body.appendChild(el)
	}, html)
	await sleep(hold)
	await page.evaluate(() => document.getElementById('demo-card')?.remove())
}
function esc(text) {
	return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}
function chapter(title) {
	const s = Math.max(0, Math.round((Date.now() - started) / 1000))
	chapters.push(`${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')} ${title}`)
}
async function goto(url) {
	await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 90000 })
	await ensureStyle()
	if (currentCaption) {
		await caption(currentCaption)
	}
}

// Opens a file's sidebar on the Archive tab and waits for the fields.
async function openArchiveTab(file) {
	const id = fileId(file)
	const dir = path.posix.dirname(`/${file}`)
	await goto(`${NC}/index.php/apps/files/files/${id}?dir=${encodeURIComponent(dir)}&opendetails=true`)
	await page.getByRole('tab', { name: /^(Archief|Archive)$/ }).click({ timeout: 90000 })
	await page.locator('.archiefmeta-tab__fields').waitFor({ timeout: 60000 })
	await sleep(600)
}
async function highlightField(labelRegex) {
	const field = page.locator('.archiefmeta-tab__field').filter({ has: page.locator('.archiefmeta-tab__label', { hasText: labelRegex }) }).first()
	await field.scrollIntoViewIfNeeded()
	await field.evaluate((el) => el.classList.add('demo-highlight'))
	return field
}
async function still(name) {
	await page.screenshot({ path: path.join(OUT, `${name}.png`) })
}

// ---------- demo data (fictitious) ----------

const BESLUIT = 'Raadsbesluit 2026-014 Speelplaats Zuiddrecht.txt'
const CONCEPT = 'Concept notitie wijkoverleg.txt'
const NOTULEN = 'Notulen raadsvergadering 12 november.txt'
const VERNIETIG = 'Aanvraag evenementenvergunning 2019.txt'
const STRIKT = 'Bouwvergunning Kerkstraat 4.txt'

function seed() {
	upload(BESLUIT, 'Gemeente Zuiddrecht. Raadsbesluit 2026-014 over de speelplaats aan de Molenweg. Verzonnen voorbeeld.\n')
	upload(CONCEPT, 'Concept notitie voor het wijkoverleg. Verzonnen voorbeeld.\n')
	upload(NOTULEN, 'Notulen van de raadsvergadering van 12 november. Verzonnen voorbeeld.\n')
	upload(VERNIETIG, 'Aanvraag evenementenvergunning 2019, versie 1. Verzonnen voorbeeld.\n')
	upload(VERNIETIG, 'Aanvraag evenementenvergunning 2019, versie 2. Verzonnen voorbeeld.\n')
	upload(STRIKT, 'Bouwvergunning Kerkstraat 4. Verzonnen voorbeeld.\n')
	mkcol('Besluiten')

	const key = `urn:oid:${fileId(BESLUIT)}`
	s3api('put-object-retention', '--bucket', 'nc-primary', '--key', key, '--retention', `{"Mode":"GOVERNANCE","RetainUntilDate":"${UNTIL}"}`)
	const tags = {
		'mdto-classificatie': 'Openbaar',
		'mdto-waardering': 'V',
		'mdto-informatiecategorie': 'Primair beleid',
		'mdto-informatiecategorie-begripcode': '2.1.1',
		'mdto-informatiecategorie-begripbegrippenlijst': 'Selectielijst gemeenten 2020',
		'mdto-zorgdrager-1': 'Gemeente Zuiddrecht',
		'mdto-zorgdrager-2': 'Regionaal Archief Zuiddrecht',
		'mdto-identificatie': 'ZD-2026-0014',
	}
	let existing = []
	try {
		existing = JSON.parse(s3api('get-object-tagging', '--bucket', 'nc-primary', '--key', key, '--output', 'json')).TagSet || []
	} catch {
		console.log(`no tags yet on ${key}`)
	}
	const tagSet = existing.filter((t) => !(t.Key in tags)).concat(Object.entries(tags).map(([Key, Value]) => ({ Key, Value })))
	console.log(mask(s3api('put-object-tagging', '--bucket', 'nc-primary', '--key', key, '--tagging', JSON.stringify({ TagSet: tagSet }))))
	console.log(`seed: ${BESLUIT} ${key} record ${recordId(BESLUIT)}`)
	occ('archiefmeta:refresh', fileId(BESLUIT))

	s3api('put-object-retention', '--bucket', 'nc-primary', '--key', `urn:oid:${fileId(VERNIETIG)}`, '--retention', `{"Mode":"GOVERNANCE","RetainUntilDate":"${UNTIL}"}`)
	s3api('put-object-retention', '--bucket', 'nc-primary', '--key', `urn:oid:${fileId(STRIKT)}`, '--retention', `{"Mode":"COMPLIANCE","RetainUntilDate":"${UNTIL}"}`)
	occ('archiefmeta:refresh', fileId(VERNIETIG))
	occ('archiefmeta:refresh', fileId(STRIKT))
	occ('archiefmeta:resolver:export')
}

// ---------- the film ----------

async function main() {
	seed()

	const browser = await chromium.launch({ executablePath: process.env.CHROME || undefined, headless: true })
	// Log in without recording, so the video starts on the title card.
	const login = await browser.newContext({ viewport: SIZE, locale: 'nl-NL' })
	const lp = await login.newPage()
	await lp.goto(`${NC}/index.php/login`)
	await lp.locator('#user').fill(USER)
	await lp.locator('#password').fill(PASS)
	await lp.locator('button[type=submit]').click()
	await lp.waitForURL(/apps\//, { waitUntil: 'domcontentloaded', timeout: 90000 })
	// Warm the Files app once, so the first scene does not wait on caches.
	await lp.goto(`${NC}/index.php/apps/files/`, { waitUntil: 'networkidle', timeout: 90000 }).catch(() => {})
	const state = await login.storageState()
	await login.close()

	const context = await browser.newContext({ viewport: SIZE, locale: 'nl-NL', storageState: state, recordVideo: { dir: path.join(OUT, 'raw'), size: SIZE } })
	page = await context.newPage()
	started = Date.now()
	await page.goto(`${NC}/index.php/apps/files/`, { waitUntil: 'domcontentloaded', timeout: 90000 })

	chapter('Inleiding')
	await card(`<h1>Archiefwaardige opslag in Nextcloud</h1>
		<p>Demonstratie iteratie 1: D2, D3 en D5</p>
		<p>${new Date().toLocaleDateString('nl-NL', { day: 'numeric', month: 'long', year: 'numeric' })}</p>
		<p><small>Alles wat u ziet is echt, de gegevens zijn verzonnen.</small></p>`, 5000)

	// --- D3 ---
	chapter('D3 Metagegevens uit de opslaglaag')
	await caption('D3. Open een raadsbesluit en kies de tab Archief.')
	await openArchiveTab(BESLUIT)
	await caption('De tab toont de archiefgegevens die de opslaglaag over dit bestand bewaart.', 3500)
	await highlightField(/Bewaartermijn|Retention/)
	await caption('De bewaartermijn komt van het slot op het object in S3. Met bron en tijdstip van uitlezen.', 4500)
	await highlightField(/Waardering|Appraisal/)
	await caption('Waardering en informatiecategorie komen uit de tags op het object.', 3500)
	await highlightField(/Zorgdrager|Custodian/)
	await caption('Ook de zorgdragers en de classificatie lezen we uit de opslag.', 3500)
	await still('d3-tab')
	await terminal('De opslaglaag zelf', [
		[`aws s3api get-object-retention --bucket nc-primary --key urn:oid:${fileId(BESLUIT)}`, s3api('get-object-retention', '--bucket', 'nc-primary', '--key', `urn:oid:${fileId(BESLUIT)}`, '--output', 'yaml')],
		[`aws s3api get-object-tagging --bucket nc-primary --key urn:oid:${fileId(BESLUIT)}`, s3api('get-object-tagging', '--bucket', 'nc-primary', '--key', `urn:oid:${fileId(BESLUIT)}`, '--output', 'yaml').split('\n').slice(0, 18).join('\n')],
	], 6000)
	await closeTerminal()
	await caption('Niemand kan deze waarden in Nextcloud wijzigen. Er is geen bewerkknop.', 3000)
	const proppatch = dav('PROPPATCH', BESLUIT, ['--data', '<d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:set><d:prop><nc:metadata-archiefmeta-classificatie>Geheim</nc:metadata-archiefmeta-classificatie></d:prop></d:set></d:propertyupdate>'])
	await terminal('Wijzigen via WebDAV wordt geweigerd', [
		[`curl -X PROPPATCH ... nc:metadata-archiefmeta-classificatie=Geheim  "${BESLUIT}"`, `HTTP ${proppatch.status}\n${(proppatch.body.match(/<d:status>[^<]*<\/d:status>/g) || []).join('\n') || davMessage(proppatch.body)}`],
	], 4500)
	await closeTerminal()

	// --- D5 ---
	chapter('D5 Een vaste identificatie')
	await caption('D5. Elk bestand krijgt een vaste identificatie: het record-ID.')
	await openArchiveTab(NOTULEN)
	const rid = recordId(NOTULEN)
	await highlightField(/Record|Identificatie|Identifier/)
	await caption(`Het record-ID van de notulen: ${rid}`, 4000)

	const steps = [
		['Hernoemen', NOTULEN, 'Notulen raad 12 november 2026.txt'],
		['Verplaatsen naar een map', 'Notulen raad 12 november 2026.txt', 'Besluiten/Notulen raad 12 november 2026.txt'],
		['Naar andere opslag: de S3-netwerkschijf', 'Besluiten/Notulen raad 12 november 2026.txt', 'Archief-S3/Notulen raad 12 november 2026.txt'],
		['Naar andere opslag: de lokale schijf', 'Archief-S3/Notulen raad 12 november 2026.txt', 'Lokale-schijf/Notulen raad 12 november 2026.txt'],
	]
	let now = NOTULEN
	for (const [label, from, to] of steps) {
		const moved = dav('MOVE', from, ['-H', `Destination: ${DAV}/${encodeURI(to)}`])
		now = to
		await caption(`${label}. Het record-ID blijft hetzelfde.`)
		await openArchiveTab(now)
		await highlightField(/Record|Identificatie|Identifier/)
		await terminal(label, [
			[`curl -X MOVE "${from}" -> "${to}"`, `HTTP ${moved.status}`],
			[`occ archiefmeta:show "${USER}/files/${now}" (record-ID)`, recordId(now)],
		], 4500)
		await closeTerminal()
	}
	await still('d5-local')

	occ('archiefmeta:resolver:export')
	chapter('D5 De resolver buiten Nextcloud')
	await caption('De resolver draait buiten Nextcloud en kent alleen het record-ID.')
	const first = run('curl', ['-s', '-o', '/dev/null', '-w', '%{http_code} -> %{redirect_url}', `${RESOLVER}/r/${rid}`], { allowFail: true })
	await terminal('De resolver stuurt door naar de huidige plek', [
		[`curl -I ${RESOLVER}/r/${rid}`, first],
	], 4500)
	await closeTerminal()
	await caption('Open de link van de resolver: u komt uit bij het bestand op de nieuwe plek.')
	await goto(`${RESOLVER}/r/${rid}`)
	await page.waitForLoadState('domcontentloaded')
	await caption('Open de link van de resolver: u komt uit bij het bestand op de nieuwe plek.')
	try {
		await page.getByRole('tab', { name: /^(Archief|Archive)$/ }).click({ timeout: 60000 })
		await page.locator('.archiefmeta-tab__fields').waitFor({ timeout: 60000 })
		await sleep(600)
		await highlightField(/Record|Identificatie|Identifier/)
	} catch (error) {
		console.log(`resolver landing: no Archive tab (${error.message.split('\n')[0]})`)
	}
	await caption(`Hetzelfde record-ID, nu op de lokale schijf: ${rid}`, 4500)
	await still('d5-resolver')

	// --- D2 scenario 1 ---
	chapter('D2 Verwijderen tijdens de bewaartermijn')
	await caption('D2. Probeer het raadsbesluit te verwijderen. Het valt nog onder de bewaartermijn.')
	await goto(`${NC}/index.php/apps/files/`)
	const row = page.locator(`[data-cy-files-list-row-name="${BESLUIT}"]`)
	await row.waitFor({ timeout: 60000 })
	await sleep(1500)
	let uiRefused = false
	try {
		await row.click({ button: 'right' })
		await page.getByRole('menuitem', { name: DELETE_ITEM }).first().click({ timeout: 10000 })
		// NC 35 shows "Bestand verwijderen: mislukt" in an error toast; match the text, not a class.
		const toast = page.getByText(/verwijderen: mislukt|delete.*failed/i).first()
		await toast.waitFor({ timeout: 8000 })
		await toast.evaluate((el) => (el.closest('.toastify, .toast') || el).classList.add('demo-highlight'))
		await caption('Nextcloud weigert: "Bestand verwijderen: mislukt". Het bestand blijft staan.')
		console.log(`delete refused in the UI, toast: ${await toast.innerText()}`)
		uiRefused = true
		await sleep(3500)
	} catch (error) {
		console.log(`UI delete of ${BESLUIT}: ${error.message.split('\n')[0]}`)
		await page.keyboard.press('Escape').catch(() => {})
	}
	await still('d2-refused-ui')
	const del = dav('DELETE', BESLUIT)
	await terminal('Nextcloud weigert, met de reden', [
		[`curl -X DELETE "${BESLUIT}"`, `HTTP ${del.status}\n${davMessage(del.body)}`],
	], 5000)
	await closeTerminal()
	await caption(uiRefused ? 'De server geeft de reden met de datum. Het bestand blijft staan.' : 'Nextcloud weigert en noemt de datum. Het bestand blijft staan.', 3000)

	await caption('Een bestand zonder slot verwijdert u zoals altijd.')
	const crow = page.locator(`[data-cy-files-list-row-name="${CONCEPT}"]`)
	try {
		await crow.click({ button: 'right' })
		await page.getByRole('menuitem', { name: DELETE_ITEM }).first().click({ timeout: 10000 })
		await crow.waitFor({ state: 'detached', timeout: 15000 })
	} catch (error) {
		console.log(`UI delete of ${CONCEPT}: ${error.message.split('\n')[0]}`)
		await page.keyboard.press('Escape').catch(() => {})
		dav('DELETE', CONCEPT)
		await goto(`${NC}/index.php/apps/files/`)
	}
	await sleep(3000)
	await terminal('Het logboek', [[`grep "archiefmeta deletion-refused" nextcloud.log`, logLines('deletion-refused', 2)]], 5000)
	await closeTerminal()

	// --- D2 scenario 2 ---
	chapter('D2 Vernietigen na een vernietigingsbesluit')
	const vkey = `urn:oid:${fileId(VERNIETIG)}`
	const vrid = recordId(VERNIETIG)
	await caption('D2. Een vergunningaanvraag uit 2019 mag weg. Eerst de versies in de opslag.')
	await terminal('Voor de vernietiging', [[`aws s3api list-object-versions --bucket nc-primary --prefix ${vkey}`, versions('nc-primary', vkey)]], 4500)
	const reg = occ('archiefmeta:destruction:register', 'VB-2026-001', '--date=2026-12-01', '--decided-by=Gemeentesecretaris', `--registered-by=${USER}`, vrid)
	const exe = occ('archiefmeta:destruction:execute', 'VB-2026-001', `--user=${USER}`)
	await caption('Registreer het vernietigingsbesluit en voer het uit, met het aparte vernietigingsaccount.')
	await terminal('Vernietigingsbesluit VB-2026-001', [
		[`occ archiefmeta:destruction:register VB-2026-001 --date=2026-12-01 --decided-by=Gemeentesecretaris ${vrid}`, reg],
		['occ archiefmeta:destruction:execute VB-2026-001', exe],
		[`aws s3api list-object-versions --bucket nc-primary --prefix ${vkey}`, versions('nc-primary', vkey) || '(geen versies meer)'],
	], 7000)
	await closeTerminal()
	await caption('Het bestand is weg uit Nextcloud. Elke versie is weg uit de bucket.')
	await goto(`${NC}/index.php/apps/files/`)
	await sleep(3500)
	await terminal('Het logboek noemt het record-ID en het besluit', [[`grep "archiefmeta destruction" nextcloud.log`, logLines('destruction', 2)]], 5500)
	await closeTerminal()

	const srid = recordId(STRIKT)
	occ('archiefmeta:destruction:register', 'VB-2026-002', '--date=2026-12-02', '--decided-by=Gemeentesecretaris', `--registered-by=${USER}`, srid)
	const strict = occ('archiefmeta:destruction:execute', 'VB-2026-002', `--user=${USER}`)
	await caption('Een record in COMPLIANCE-modus kan niemand eerder vernietigen. Ook dan weigert Nextcloud.')
	await terminal('COMPLIANCE-slot: geweigerd', [['occ archiefmeta:destruction:execute VB-2026-002', strict], ['occ archiefmeta:destruction:list', occ('archiefmeta:destruction:list')]], 6500)
	await closeTerminal()
	await caption('')

	// --- closing cards ---
	chapter('Geautomatiseerde tests en documenten')
	await card(`<h1>Automatisch getest</h1>
		<p>Elke wijziging draait de acceptatietests op een echte Nextcloud met S3 Object Lock.</p>
		<ul>${RUNS.map((u, i) => `<li>${i === 0 ? 'D2' : 'D5'}: <small>${esc(u)}</small></li>`).join('')}</ul>`, 6000)
	await card(`<h1>Wat iteratie 1 opleverde</h1>
		<ul><li>D2: Nextcloud respecteert het slot van de opslag, en vernietigt na een besluit</li>
		<li>D3: archiefgegevens uit de opslaglaag, alleen-lezen, met bron</li>
		<li>D5: een vaste identificatie en een resolver buiten Nextcloud</li></ul>
		<p>De documenten D1, D4 en D6:</p>
		<p><small>archiefmeta.conduction.nl/project/d1-analyse · /d4-verslag · /installatie · /architectuur · /acceptatie</small></p>
		<p>Wat bij Nextcloud zelf hoort, staat op archiefmeta.conduction.nl/project/stand-nextcloud.</p>`, 7000)
	await card(`<h1>archiefmeta.conduction.nl</h1><p>Broncode: github.com/ConductionNL/archiefmeta (AGPL)</p>`, 4000)

	await context.close()
	await browser.close()
	writeFileSync(path.join(OUT, 'chapters.txt'), chapters.join('\n') + '\n')
	console.log(chapters.join('\n'))
}

main().catch(async (error) => {
	console.error(error)
	try {
		await page?.screenshot({ path: path.join(OUT, 'failed.png') })
		await page?.context().close()
	} catch {}
	process.exit(1)
})
