/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Screenshots the Archive tab of files with a record ID.
// Usage: NC_URL=... NC_USER=... NC_PASS=... PLAYWRIGHT=<path to playwright> node record-id-screenshot.cjs <out-dir> <name>=<fileid>:<folder>...

const path = require('node:path')
const { chromium } = require(process.env.PLAYWRIGHT || 'playwright')

const base = process.env.NC_URL || 'http://127.0.0.1:8310'
const [outDir, ...targets] = process.argv.slice(2)

;(async () => {
	const browser = await chromium.launch({ executablePath: process.env.CHROME || '/opt/google/chrome/chrome', headless: true })
	const page = await browser.newPage({ viewport: { width: 1440, height: 1400 }, locale: process.env.NC_LOCALE || 'en-US' })
	// A new user sees the first run wizard on top of everything; hide it.
	await page.addInitScript(() => {
		document.addEventListener('DOMContentLoaded', () => {
			const style = document.createElement('style')
			style.textContent = '#firstrunwizard { display: none !important; }'
			document.head.appendChild(style)
		})
	})
	await page.goto(`${base}/login`)
	await page.locator('#user').fill(process.env.NC_USER)
	await page.locator('#password').fill(process.env.NC_PASS)
	await page.locator('button[type=submit]').click()
	await page.waitForURL(/apps\//, { waitUntil: 'domcontentloaded', timeout: 90000 })

	for (const target of targets) {
		const [name, spec] = target.split('=')
		const [fileId, dir = '/'] = spec.split(':')
		await page.goto(`${base}/apps/files/files/${fileId}?dir=${encodeURIComponent(dir)}&opendetails=true`, { waitUntil: 'domcontentloaded', timeout: 90000 })
		try {
			await page.getByRole('tab', { name: process.env.TAB_NAME || 'Archive' }).click({ timeout: 90000 })
		} catch (error) {
			await page.screenshot({ path: path.join(outDir, `${name}-failed.png`) })
			throw error
		}
		await page.locator('.archiefmeta-tab__fields').waitFor({ timeout: 60000 })
		await page.waitForTimeout(500)
		const file = path.join(outDir, `${name}.png`)
		await page.locator('.archiefmeta-tab__field').last().scrollIntoViewIfNeeded()
		await page.waitForTimeout(300)
		await page.screenshot({ path: file })
		console.log(file)
	}
	await browser.close()
})().catch((error) => {
	console.error(error)
	process.exit(1)
})
