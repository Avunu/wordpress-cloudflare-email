// Shared helpers for the wp-playground test harness: boot a WordPress instance with the
// built plugin mounted, run PHP against it, and a tiny assertion tally.
import { runCLI } from "@wp-playground/cli";
import { fileURLToPath } from "node:url";
import { dirname, resolve } from "node:path";
import { existsSync } from "node:fs";
import { createServer } from "node:net";

export const HARNESS_DIR = dirname(fileURLToPath(import.meta.url));
export const REPO_ROOT = resolve(HARNESS_DIR, "..", "..");
export const PLUGIN_PATH = "cloudflare-email/cloudflare-email.php";

// System Chrome (no Playwright browser download needed). Override with CHROME_PATH.
export const CHROME_PATH = process.env.CHROME_PATH ?? "/run/current-system/sw/bin/google-chrome-stable";

// The self-hosted runner's service filters the capset syscall, which kills Chromium's zygote
// ("Did not receive ping from zygote child") and crashes the first page. Without the sandbox
// there is nothing for the zygote to set up, so both are off; this harness only loads the
// local playground.
export const CHROME_ARGS = ["--no-sandbox", "--no-zygote"];

/**
 * A port nothing is listening on right now. The self-hosted runner hosts several job runners on
 * one network namespace, so a fixed port collides with another repo's job (EADDRINUSE).
 */
async function freePort() {
	return new Promise((ok, fail) => {
		const srv = createServer();
		srv.once("error", fail);
		srv.listen(0, () => {
			const { port } = srv.address();
			srv.close(() => ok(port));
		});
	});
}

/**
 * Boot a playground server with the built plugin + test mu-plugins mounted and the plugin
 * activated. The plugin requires PHP 8.4 (WordPress enforces the "Requires PHP" header on
 * activation), so we always boot 8.4. Pass a WordPress version via WP_VERSION / the wp arg.
 * Returns the RunCLIServer (dispose it with `await server[Symbol.asyncDispose]()`).
 */
export async function bootPlayground({ wp = process.env.WP_VERSION ?? "latest", port } = {}) {
	if (!existsSync(resolve(REPO_ROOT, "build/index.js"))) {
		throw new Error("build/index.js is missing — run `npm run build` in the repo root first.");
	}
	// The plugin's entrypoint returns early (no PSR-4 autoloader → no classes, no hooks) when
	// vendor/autoload.php is absent, which reads downstream as a confusing "Class not found" /
	// plugin-inactive cascade. Fail fast with the real cause instead.
	if (!existsSync(resolve(REPO_ROOT, "vendor/autoload.php"))) {
		throw new Error("vendor/autoload.php is missing — run `composer install` in the repo root first.");
	}
	return runCLI({
		command: "server",
		php: "8.4",
		wp,
		port: port ?? (await freePort()),
		login: true,
		quiet: true,
		mount: [
			{ hostPath: REPO_ROOT, vfsPath: "/wordpress/wp-content/plugins/cloudflare-email" },
			{ hostPath: resolve(HARNESS_DIR, "mu-plugins"), vfsPath: "/wordpress/wp-content/mu-plugins" },
		],
		blueprint: {
			steps: [{ step: "activatePlugin", pluginPath: PLUGIN_PATH }],
		},
	});
}

const MARK = "@@CFE@@";

/**
 * Run PHP against the booted WordPress (full bootstrap: wp-load fires plugins_loaded, so
 * Plugin::init / Log::maybeUpgrade run every call). The snippet is a function body with
 * `$wpdb` in scope that must `return` a JSON-encodable value; any stray output it produces
 * (notices, warnings) is discarded, and the returned value is emitted between markers.
 * `before` is PHP to run ahead of WordPress, as wp-config.php would (constants).
 */
export async function phpJson(server, snippet, before = "") {
	const code = `<?php
${before}
require '/wordpress/wp-load.php';
ob_start();
$__data = (function () {
	global $wpdb;
	${snippet}
})();
ob_end_clean();
echo ${JSON.stringify(MARK)} . wp_json_encode($__data) . ${JSON.stringify(MARK)};`;
	let res;
	try {
		res = await server.playground.run({ code });
	} catch (err) {
		// PHP fatals surface as a thrown PHPExecutionFailureError whose default
		// stringification dumps the entire response body as a byte-indexed object —
		// unreadable in CI logs. Extract just the "Fatal error: ..." line WordPress
		// prints instead.
		const raw = String(err?.message ?? err);
		const fatal = /<b>Fatal error<\/b>:\s*(.*?)(?:<br|\s+in\s+<b>)/is.exec(raw) ?? /Fatal error:\s*(.*)/i.exec(raw);
		throw new Error(fatal ? `PHP fatal error: ${fatal[1].trim()}` : `PHP execution failed: ${raw.slice(0, 300)}`);
	}
	const text = res.text ?? "";
	const start = text.indexOf(MARK);
	const end = text.lastIndexOf(MARK);
	if (start === -1 || end === start) {
		throw new Error(`PHP produced no marked JSON. Raw output:\n${text}`);
	}
	const json = text.slice(start + MARK.length, end).trim();
	try {
		return JSON.parse(json);
	} catch {
		throw new Error(`PHP output was not valid JSON: ${json}`);
	}
}
