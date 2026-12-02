// Whether the walk of one stablecoin may be skipped because of a testnet reset. Takes the asset
// (RLUSD or USDC), reads the shop's log on stdin and exits 0 ("skip, with a warning") only when all
// of this holds:
//   - the shop's setup left this asset off because its issuer is not back
//     ("<asset> is off: its issuer r… is not on the testnet", or "… has an account on the testnet
//     that does not issue");
//   - that issuer is still not back on the testnet: no account, or an account without DefaultRipple
//     (anybody can send a deleted address the reserve; only the holder of its key can switch on
//     DefaultRipple, which every issuer of these stablecoins sets);
//   - the testnet is younger than sixty days of ledgers (validated ledger index below 1 600 000,
//     about 3.24 s per ledger): a reset starts the index at 1, and the issuers of RLUSD and USDC
//     come back only when Ripple and Circle create them again.
// Anything else exits 1 and the walk runs, so it fails where it should: an issuer missing longer
// than a reset explains may have come back under another address, and only the issuer's own
// documentation says which. Each asset is decided by itself: the one whose issuer is back is walked
// while the other is still skipped. The same rule as the end-to-end harness (src/chains/xrpl/reset.ts).
//
//   docker compose logs --no-color <service> | node reset.mjs RLUSD
const RPC = 'https://s.altnet.rippletest.net:51234';
const RESET_WINDOW_LEDGERS = 1_600_000;
const SECONDS_PER_LEDGER = 3.24;
const ASSETS = ['RLUSD', 'USDC'];
// One fixed pattern for both assets; the asset asked for is compared afterwards, never put into it.
const OFF = /\[ledger-direct-try\] (RLUSD|USDC) is off: its issuer (r[1-9A-HJ-NP-Za-km-z]{24,34}) (?:is not on the testnet|has an account on the testnet that does not issue)/g;
/** lsfDefaultRipple of an AccountRoot. */
const LSF_DEFAULT_RIPPLE = 0x00800000;

const asset = process.argv[2];
if (!ASSETS.includes(asset)) {
  console.error(`usage: node reset.mjs ${ASSETS.join('|')} < the shop's log`);
  process.exit(2);
}

const rpc = async (method, params) => {
  const response = await fetch(RPC, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ method, params: [params] }), signal: AbortSignal.timeout(20_000) });
  if (!response.ok) throw new Error(`${method}: HTTP ${response.status}`);
  return (await response.json()).result;
};

const walk = (why) => {
  console.log(`walking ${asset}: ${why}`);
  process.exit(1);
};

let log = '';
for await (const chunk of process.stdin) log += chunk;

const issuers = [...new Set([...log.matchAll(OFF)].filter((m) => m[1] === asset).map((m) => m[2]))];
if (issuers.length === 0) walk('the shop did not report a missing issuer');

try {
  const ledgerIndex = Number((await rpc('ledger', { ledger_index: 'validated' })).ledger_index);
  const missing = [];
  for (const issuer of issuers) {
    const result = await rpc('account_info', { account: issuer, ledger_index: 'validated' });
    if (result.error === 'actNotFound') missing.push(`${issuer} is not on the testnet`);
    else if (result.error || !Number.isInteger(result.account_data?.Flags)) throw new Error(`account_info ${issuer}: ${result.error ?? 'no flags in the answer'}`);
    else if ((result.account_data.Flags & LSF_DEFAULT_RIPPLE) === 0) missing.push(`${issuer} has an account on the testnet that does not issue (no DefaultRipple)`);
  }
  if (missing.length === 0) walk(`the issuer is back (${issuers.join(', ')}); restart the stack so the shop sets its trust line`);
  const days = Math.round(((ledgerIndex * SECONDS_PER_LEDGER) / 86_400) * 10) / 10;
  if (!Number.isFinite(ledgerIndex) || ledgerIndex >= RESET_WINDOW_LEDGERS) {
    console.log(`::error title=Stablecoin issuer missing::${asset}: its issuer ${missing.join('; ')}, about ${days} days (ledger ${ledgerIndex}) after the testnet started again — longer than a reset explains; has the issuer come back under another address? (only from the issuer's own documentation)`);
    process.exit(1);
  }
  const line = `${asset} not walked: its issuer ${missing.join('; ')}, which started again about ${days} days ago (ledger ${ledgerIndex}); a reset, the issuer has not come back yet`;
  console.log(`warning: ${line}`);
  if (process.env.GITHUB_ACTIONS === 'true') console.log(`::warning title=Testnet reset::${line}`);
  process.exit(0);
} catch (error) {
  walk(`the testnet could not be asked (${error instanceof Error ? error.message : String(error)})`);
}
