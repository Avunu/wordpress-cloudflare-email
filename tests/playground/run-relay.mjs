// Test D — sending through the email relay (wp-playground, no browser). The site has the relay's URL
// and secret and no Cloudflare credential; mu-plugins/mock-relay.php checks the signature.
import { bootPlayground, phpJson } from "./lib.mjs";
import { tally } from "./assert.mjs";

const RELAY_URL = "https://relay.test/send/site";

const t = tally();
console.log(`Test D — sending through the relay (WordPress ${process.env.WP_VERSION ?? "latest"})\n`);

/** The wp-config.php constants of a site that uses the relay. */
const config = (url = RELAY_URL, secret = "relay-test-secret-0123456789") =>
	`define('CLOUDFLARE_EMAIL_RELAY_URL', '${url}');
	define('CLOUDFLARE_EMAIL_RELAY_SECRET', '${secret}');`;

/** As WooCommerce does around each of its messages, with an address of a domain the relay refuses. */
const SHOP = "add_filter('wp_mail_from', fn() => 'shop@elsewhere.test');";

/** Send one message and report what the relay saw and what the log says. */
const send = (server, { to = "['one@example.com']", headers = "[]", answers = "[]", before = config(), prepare = "" } = {}) =>
	phpJson(
		server,
		`$GLOBALS['relay_mock_requests'] = [];
		$GLOBALS['relay_mock_sent'] = [];
		$GLOBALS['relay_mock_answers'] = ${answers};
		$GLOBALS['cloudflare_email_mock_sends'] = [];
		${prepare}
		$sent = wp_mail(${to}, 'Relay subject', 'body', ${headers});
		$t = $wpdb->prefix . 'cloudflare_email_log';
		return [
			'sent'     => (bool) $sent,
			'requests' => $GLOBALS['relay_mock_requests'],
			'went_out' => array_sum($GLOBALS['relay_mock_sent']),
			'api'      => count($GLOBALS['cloudflare_email_mock_sends']),
			'row'      => $wpdb->get_row("SELECT status, error FROM $t WHERE subject = 'Relay subject' ORDER BY id DESC LIMIT 1", ARRAY_A),
		];`,
		before,
	);

let server;
try {
	server = await bootPlayground();

	// The vector every project of the suite pins (spec/outbound-contract.json of cloudflare-email).
	let r = await phpJson(server, `return \\CloudflareEmail\\Client::signature('key', '1700000000', '0123456789abcdef', 'hello');`);
	t.check("the signature matches the shared test vector", r === "v1=5857988a9e1ecc94b4afe14f9486faaf347e04c229f3dca64c0003f40954779a", r);

	r = await send(server, { to: "['One <one@example.com>']", headers: "['Cc: two@example.com']" });
	t.check("wp_mail() succeeds through the relay with no API token", r.sent && r.went_out === 1, JSON.stringify(r));
	t.check(
		"one signed request goes to the send URL, without a token or redirects",
		r.requests.length === 1 && r.requests[0].url === RELAY_URL && r.requests[0].auth === null && r.requests[0].redirection === 0,
		JSON.stringify(r.requests),
	);
	t.check("the Cloudflare API is not called", r.api === 0);
	t.check("the recipients arrive as WordPress built them", r.requests[0]?.mail?.cc?.[0] === "two@example.com");
	t.check("the send is logged as 'sent'", r.row?.status === "sent", JSON.stringify(r.row));

	r = await send(server, { headers: "['From: Shop <shop@elsewhere.test>']", before: `${config()}\ndefine('CLOUDFLARE_EMAIL_FORCE_FROM', 'true');`, prepare: SHOP });
	t.check("a forced sender replaces the one a shop sets", r.sent && r.requests[0]?.mail?.from?.address === "no-reply@example.com", JSON.stringify(r.requests[0]?.mail?.from));
	r = await send(server, { prepare: SHOP });
	t.check("without it the shop's own stays", r.requests[0]?.mail?.from?.address === "shop@elsewhere.test", JSON.stringify(r.requests[0]?.mail?.from));

	r = await send(server, { answers: "['lost']" });
	t.check(
		"a lost answer is retried under the same id, so the message goes out once",
		r.sent && r.requests.length === 2 && r.requests[0].id === r.requests[1].id && r.went_out === 1,
		JSON.stringify(r),
	);

	r = await send(server, { answers: "[503, 503]" });
	t.check("a relay that stays unavailable fails the send after two attempts", !r.sent && r.requests.length === 2);
	t.check("and the log says so", r.row?.status === "failed" && /Email relay error 503: E_UPSTREAM/.test(r.row?.error), JSON.stringify(r.row));

	r = await send(server, { answers: "[302]" });
	t.check("a redirect is a failure, not a second request", !r.sent && r.requests.length === 1, JSON.stringify(r.row));

	r = await send(server, { before: config(RELAY_URL, "not-the-right-secret") });
	t.check("a wrong secret fails without a retry", !r.sent && r.requests.length === 1 && /401: E_UNAUTHORIZED/.test(r.row?.error), JSON.stringify(r.row));

	r = await send(server, { before: config("https://relay.test/send/site/verify") });
	t.check("a URL that is not a send URL is refused before any request", !r.sent && r.requests.length === 0 && /must look like/.test(r.row?.error), JSON.stringify(r.row));

	r = await send(server, { to: "['suppressed@example.com']" });
	t.check(
		"a suppressed sole recipient is named in the log",
		!r.sent && /suppressed recipient\(s\): suppressed@example\.com/.test(r.row?.error),
		JSON.stringify(r.row),
	);
	r = await send(server, { to: "['one@example.com', 'suppressed@example.com']" });
	t.check("one of several cannot be named, and the log says why", !r.sent && /does not say which recipient/.test(r.row?.error), JSON.stringify(r.row));
	t.check("the suppression list is not asked for", r.api === 0);
	t.check("the admin is told", r.requests.length === 2 && /rejected/.test(r.requests[1].mail.subject), JSON.stringify(r.requests));

	const verify = `return \\CloudflareEmail\\Client::verify();`;
	r = await phpJson(server, verify, config());
	t.check("verify accepts the secret and lists the domains", r.valid && /example\.com/.test(r.message), r.message);
	r = await phpJson(server, verify, config(RELAY_URL, "not-the-right-secret"));
	t.check("verify refuses a wrong secret", !r.valid && /E_UNAUTHORIZED/.test(r.message), r.message);
	r = await phpJson(server, verify, config("http://relay.test/send/site"));
	t.check("verify refuses a URL without https", !r.valid && /must look like/.test(r.message), r.message);

	r = await phpJson(
		server,
		`return ['configured' => \\CloudflareEmail\\Config::isConfigured(), 'hooked' => has_filter('pre_wp_mail', ['CloudflareEmail\\Plugin', 'interceptMail'])];`,
		`${config(RELAY_URL, "")}
		define('CLOUDFLARE_EMAIL_ACCOUNT_ID', 'left-over');
		define('CLOUDFLARE_EMAIL_API_TOKEN', 'left-over');`,
	);
	t.check("a relay URL without a secret is not configured, even with an old API token", !r.configured && r.hooked === false, JSON.stringify(r));
} catch (err) {
	console.error(`\nUnexpected error: ${err.message}`);
	t.check("test completed without an unexpected error", false, err.message);
} finally {
	if (server) await server[Symbol.asyncDispose]();
}

console.log(t.failures ? `\nTest D FAILED (${t.failures})` : "\nTest D PASSED");
process.exit(t.failures ? 1 : 0);
