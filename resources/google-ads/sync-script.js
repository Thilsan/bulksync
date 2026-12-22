/**
 * Google Ads → management dashboard sync.
 *
 * Sends each Google Ads account's campaign figures, per day, to the dashboard,
 * so its Google Ads tab can show conversions, conversion value and ROAS exactly
 * as Google Ads reports them.
 *
 * INSTALL (once):
 *   1. In Google Ads, open the manager account (Abu Issa, 884-242-6351) to
 *      cover every brand account under it. Or open one brand's own account to
 *      cover only that brand.
 *   2. Tools → Bulk actions → Scripts → the blue + → New script.
 *   3. Paste this whole file. Set ENDPOINT and SECRET below.
 *   4. Set DAYS = 400 for the first run (fills in history), click Authorize,
 *      then Run. When it finishes, set DAYS back to 35 and Save.
 *   5. Set Frequency to Hourly.
 *
 * In the dashboard, put each brand's Google Ads customer ID (e.g. 356-965-6167)
 * on its store, under Stores → edit.
 *
 * Read-only on Google Ads: it changes nothing in any account.
 */

var ENDPOINT = 'https://YOUR-DASHBOARD-DOMAIN/api/google-ads/ingest';
var SECRET   = 'PASTE-THE-SECRET-HERE';

// How many days back to resend on every run. Google Ads keeps updating
// conversions for weeks after a click, so recent days are sent again each hour.
var DAYS = 35;

// Days per request. The dashboard accepts at most 62.
var WINDOW = 31;

function main() {
  if (isManagerAccount()) {
    var accounts = AdsManagerApp.accounts().get();
    while (accounts.hasNext()) {
      var account = accounts.next();
      AdsManagerApp.select(account);
      syncCurrentAccount();
    }
  } else {
    syncCurrentAccount();
  }
}

function isManagerAccount() {
  try {
    AdsManagerApp.accounts().get();
    return true;
  } catch (e) {
    return false;
  }
}

function syncCurrentAccount() {
  var account = AdsApp.currentAccount();
  var name    = account.getName();

  try {
    var tz    = account.getTimeZone();
    var dayMs = 24 * 60 * 60 * 1000;
    var now   = new Date().getTime();

    for (var offset = 0; offset < DAYS; offset += WINDOW) {
      var last  = Math.min(offset + WINDOW, DAYS) - 1;
      var to    = Utilities.formatDate(new Date(now - offset * dayMs), tz, 'yyyy-MM-dd');
      var from  = Utilities.formatDate(new Date(now - last * dayMs), tz, 'yyyy-MM-dd');

      send({
        customer_id: account.getCustomerId(),
        currency:    account.getCurrencyCode(),
        from:        from,
        to:          to,
        rows:        campaignDays(from, to),
      }, name);
    }
  } catch (e) {
    // A manager account inside the hierarchy has no campaigns of its own;
    // one account failing must not stop the rest.
    Logger.log('Skipped ' + name + ': ' + e);
  }
}

function campaignDays(from, to) {
  var query =
    'SELECT segments.date, campaign.id, campaign.name, ' +
    'metrics.cost_micros, metrics.clicks, metrics.impressions, ' +
    'metrics.conversions, metrics.conversions_value ' +
    'FROM campaign ' +
    "WHERE segments.date BETWEEN '" + from + "' AND '" + to + "'";

  var rows   = [];
  var result = AdsApp.search(query);

  while (result.hasNext()) {
    var r = result.next();
    rows.push({
      date:              r.segments.date,
      campaign_id:       String(r.campaign.id),
      campaign_name:     r.campaign.name,
      cost:              Number(r.metrics.costMicros || 0) / 1000000,
      clicks:            Number(r.metrics.clicks || 0),
      impressions:       Number(r.metrics.impressions || 0),
      conversions:       Number(r.metrics.conversions || 0),
      conversions_value: Number(r.metrics.conversionsValue || 0),
    });
  }

  return rows;
}

function send(body, name) {
  var response = UrlFetchApp.fetch(ENDPOINT, {
    method:             'post',
    contentType:        'application/json',
    headers:            { Authorization: 'Bearer ' + SECRET, Accept: 'application/json' },
    payload:            JSON.stringify(body),
    muteHttpExceptions: true,
  });

  var code = response.getResponseCode();
  Logger.log(name + ' ' + body.from + '..' + body.to + ': ' + body.rows.length + ' rows → HTTP ' + code);

  if (code !== 200) {
    Logger.log(response.getContentText().substring(0, 500));
  }
}
