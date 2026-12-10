// Test C — browser smoke (wp-playground + headless Chrome). The only test that reproduces
// the actual production symptom: the log page must MOUNT the DataViews app (not render a
// blank screen) and must not throw. Then a sent email must appear as a row in the UI, styled
// by the compiled StyleX rules, and open in a detail modal that carries the row actions.
import { chromium } from "playwright-core";
import { bootPlayground, phpJson, CHROME_PATH, CHROME_ARGS } from "./lib.mjs";
import { tally } from "./assert.mjs";

async function login(page, url) {
	await page.goto(`${url}/wp-login.php`, { waitUntil: "networkidle" });
	if (page.url().includes("wp-login.php")) {
		await page.fill("#user_login", "admin");
		await page.fill("#user_pass", "password");
		// Wait for the redirect into wp-admin, not for network idle: the dashboard's widgets keep
		// requests open, and on the self-hosted runner the page never reached network idle.
		await Promise.all([page.waitForURL(/\/wp-admin\//, { waitUntil: "load" }), page.click("#wp-submit")]);
	}
}

const LOG_PAGE = "/wp-admin/tools.php?page=cloudflare-email-log";
const t = tally();
console.log(`Test C — browser smoke (WordPress ${process.env.WP_VERSION ?? "latest"})\n`);

let server;
let browser;
try {
	server = await bootPlayground();
	const url = server.serverUrl;
	browser = await chromium.launch({ executablePath: CHROME_PATH, args: CHROME_ARGS, headless: true });

	const page = await browser.newPage();
	// Every request is PHP running in WebAssembly; on a loaded shared runner a single wp-admin page
	// can take longer than Playwright's 30 s default.
	page.setDefaultTimeout(120_000);
	const pageErrors = [];
	const consoleErrors = [];
	page.on("pageerror", (e) => pageErrors.push(`${e.name}: ${e.message}`));
	page.on("console", (m) => {
		if (m.type() === "error") consoleErrors.push(m.text());
	});

	await login(page, url);

	// Seed one log entry so the table has a row to show.
	await phpJson(
		server,
		`wp_set_current_user(1);
		wp_mail('browser@example.com', 'Hello from the browser test', '<p>body</p>', ['Content-Type: text/html; charset=UTF-8']);
		return ['ok' => true];`,
	);

	await page.goto(`${url}${LOG_PAGE}`, { waitUntil: "networkidle" });
	// Wait for the seeded row instead of sleeping a fixed time: the table mounts first and the rows
	// follow the log REST request, which on a loaded runner (PHP in WebAssembly) can land well after
	// network idle. `count()` below does not wait, so without this the row and badge checks raced
	// the request. A row that never arrives still fails those checks once this times out.
	await page
		.getByText("Hello from the browser test")
		.first()
		.waitFor({ timeout: 60_000 })
		.catch(() => {});

	const rootHtml = await page
		.locator("#cloudflare-email-log-root")
		.innerHTML()
		.catch(() => "");
	const heading = await page.locator("h1", { hasText: "Cloudflare Email log" }).count();
	const dataviews = await page.locator(".dataviews-wrapper").count();
	const rowVisible = await page.getByText("Hello from the browser test").count();

	// The status badge is the one element whose colour comes entirely from StyleX. Its tokens
	// deliberately carry no fallback values, so this is where a missing WPDS layer (the
	// `wp-theme` stylesheet) would surface — the badge would go transparent rather than green.
	// Asserting the *computed* colour catches that, a broken build, and a stylesheet that never
	// got enqueued, none of which produce a console error.
	const badge = page.locator('#cloudflare-email-log-root span[class*="cfe"]').first();
	const badgeCount = await badge.count();
	const badgeBg = await badge
		.evaluate((el) => globalThis.getComputedStyle(el).backgroundColor)
		.catch(() => "");

	// The detail modal: wide enough for a typical email layout (the body iframe used to be squeezed
	// to ~770 px, cutting a 900 px-wide message off), with the row actions available inside it.
	await page.getByRole("button", { name: "Actions" }).first().click();
	await page.getByRole("menuitem", { name: "View" }).click();
	const modal = page.locator(".components-modal__frame");
	await modal.locator("iframe").waitFor();
	const frameWidth = await modal
		.locator("iframe")
		.evaluate((el) => el.getBoundingClientRect().width)
		.catch(() => 0);
	const modalResend = await modal.getByRole("button", { name: "Resend" }).count();
	const modalDelete = await modal.getByRole("button", { name: "Delete" }).count();

	t.check("no uncaught page errors", pageErrors.length === 0, pageErrors.join(" | "));
	t.check("no console errors", consoleErrors.length === 0, consoleErrors.slice(0, 3).join(" | "));
	t.check("the mount point is not empty (not a blank page)", rootHtml.length > 0, `${rootHtml.length} chars`);
	t.check("the log heading rendered", heading > 0);
	t.check("the DataViews app mounted", dataviews > 0);
	t.check("the sent email appears as a row", rowVisible > 0);
	t.check("the status badge carries compiled StyleX classes", badgeCount > 0);
	t.check(
		"the status badge resolves a WPDS colour (tokens have no fallback)",
		badgeBg !== "" && badgeBg !== "transparent" && badgeBg !== "rgba(0, 0, 0, 0)",
		badgeBg || "(not found)",
	);
	t.check("the email body frame is at least 900 px wide", frameWidth >= 900, `${Math.round(frameWidth)} px`);
	t.check("the detail modal offers Resend and Delete", modalResend > 0 && modalDelete > 0);
} catch (err) {
	console.error(`\nUnexpected error: ${err.message}`);
	t.check("test completed without an unexpected error", false, err.message);
} finally {
	if (browser) await browser.close();
	if (server) await server[Symbol.asyncDispose]();
}

console.log(t.failures ? `\nTest C FAILED (${t.failures})` : "\nTest C PASSED");
process.exit(t.failures ? 1 : 0);
