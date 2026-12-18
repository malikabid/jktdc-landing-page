// @ts-check
const crypto = require('crypto');
const fs = require('fs');
const net = require('net');
const path = require('path');
const { execFileSync } = require('child_process');
const { test, expect } = require('@playwright/test');
const {
  ADMIN_USER,
  ADMIN_PASS,
  getToken,
  makePdf,
} = require('./helpers');

const ADMIN_DIR = path.resolve(__dirname, '../../admin');
const LOCAL_BASE_URL = 'https://kashmirtourismofficial.test';
const CONFIGURED_BASE_URL = (process.env.BASE_URL || LOCAL_BASE_URL).replace(/\/+$/, '');
const IS_LOCAL_TARGET = CONFIGURED_BASE_URL === LOCAL_BASE_URL;

// Guard before any beforeAll/DB/settings calls: this spec mutates local DB
// fixtures and settings via PHP helpers and must never target staging or prod.
test.skip(
  !IS_LOCAL_TARGET,
  `booking.spec.js only runs against local dev (${LOCAL_BASE_URL}); refusing to run against ${CONFIGURED_BASE_URL}.`
);

/**
 * Run a small PHP snippet bootstrapped with site/admin/.env + Eloquent for
 * local test fixture setup/teardown (snapshot settings, seed near-term booking,
 * clean up test rows & private files).
 */
function runDbHelper(phpScript, inputJson = {}) {
  const stdout = execFileSync(
    'php',
    ['-r', `$adminDir = getenv('DOTK_ADMIN_DIR');\n` + phpScript],
    {
      input: JSON.stringify(inputJson),
      encoding: 'utf8',
      env: { ...process.env, DOTK_ADMIN_DIR: ADMIN_DIR },
    }
  );
  return stdout.trim() ? JSON.parse(stdout) : null;
}

function snapshotSettings() {
  return runDbHelper(`
    require $adminDir . '/vendor/autoload.php';
    Dotenv\\Dotenv::createImmutable($adminDir)->safeLoad();
    $c = new Illuminate\\Database\\Capsule\\Manager();
    $c->addConnection([
      'driver' => $_ENV['DB_CONNECTION'] ?? 'mysql',
      'host' => $_ENV['DB_HOST'] ?? 'localhost',
      'port' => $_ENV['DB_PORT'] ?? '3306',
      'database' => $_ENV['DB_DATABASE'] ?? 'dotk_admin',
      'username' => $_ENV['DB_USERNAME'] ?? 'root',
      'password' => $_ENV['DB_PASSWORD'] ?? '',
      'charset' => 'utf8mb4',
    ]);
    $c->setAsGlobal();
    $c->bootEloquent();
    $rows = $c->getConnection()->table('module_settings')->get()->map(fn($r) => (array)$r)->all();
    $maxAudit = (int) $c->getConnection()->table('settings_audit')->max('id');
    echo json_encode(['settings' => $rows, 'maxAuditId' => $maxAudit]);
  `);
}

function restoreAndCleanup(state) {
  runDbHelper(
    `
    $input = json_decode(stream_get_contents(STDIN), true) ?: [];
    require $adminDir . '/vendor/autoload.php';
    Dotenv\\Dotenv::createImmutable($adminDir)->safeLoad();
    $c = new Illuminate\\Database\\Capsule\\Manager();
    $c->addConnection([
      'driver' => $_ENV['DB_CONNECTION'] ?? 'mysql',
      'host' => $_ENV['DB_HOST'] ?? 'localhost',
      'port' => $_ENV['DB_PORT'] ?? '3306',
      'database' => $_ENV['DB_DATABASE'] ?? 'dotk_admin',
      'username' => $_ENV['DB_USERNAME'] ?? 'root',
      'password' => $_ENV['DB_PASSWORD'] ?? '',
      'charset' => 'utf8mb4',
    ]);
    $c->setAsGlobal();
    $c->bootEloquent();
    $db = $c->getConnection();
    $storage = new App\\Services\\PrivateStorage();

    if (!empty($input['bookingRefs'])) {
      $bookings = App\\Models\\Booking::whereIn('reference', $input['bookingRefs'])->get();
      foreach ($bookings as $b) {
        if ($b->id_proof_path) $storage->delete($b->id_proof_path);
        if ($b->payment_proof_path) $storage->delete($b->payment_proof_path);
        $db->table('booking_events')->where('booking_id', $b->id)->delete();
        $b->delete();
      }
    }

    if (!empty($input['bookingIds'])) {
      $bookings = App\\Models\\Booking::whereIn('id', $input['bookingIds'])->get();
      foreach ($bookings as $b) {
        if ($b->id_proof_path) $storage->delete($b->id_proof_path);
        if ($b->payment_proof_path) $storage->delete($b->payment_proof_path);
        $db->table('booking_events')->where('booking_id', $b->id)->delete();
        $b->delete();
      }
    }

    if (!empty($input['propertyIds'])) {
      foreach ($input['propertyIds'] as $pid) {
        $db->table('property_blackouts')->where('property_id', $pid)->delete();
        $db->table('property_images')->where('property_id', $pid)->delete();
        $db->table('properties')->where('id', $pid)->delete();
      }
    }

    if (!empty($input['emails'])) {
      $db->table('booking_otps')->whereIn('email', $input['emails'])->delete();
    }

    if (!empty($input['userIds'])) {
      $db->table('users')->whereIn('id', $input['userIds'])->delete();
    }

    // Clear test rate-limit buckets created during E2E run
    $db->table('rate_limits')->where('window_start', '>=', time() - 7200)->delete();

    if (isset($input['maxAuditId'])) {
      $db->table('settings_audit')->where('id', '>', (int)$input['maxAuditId'])->delete();
    }

    if (!empty($input['settings']) && is_array($input['settings'])) {
      foreach ($input['settings'] as $row) {
        $db->table('module_settings')->updateOrInsert(
          ['key' => $row['key']],
          [
            'value' => $row['value'],
            'is_secret' => $row['is_secret'],
            'updated_by' => $row['updated_by'],
            'updated_at' => $row['updated_at'],
          ]
        );
      }
    }
    echo json_encode(['ok' => true]);
    `,
    state
  );
}

function createNearTermConfirmedBooking(propertyId, email) {
  return runDbHelper(
    `
    $input = json_decode(stream_get_contents(STDIN), true);
    require $adminDir . '/vendor/autoload.php';
    Dotenv\\Dotenv::createImmutable($adminDir)->safeLoad();
    $c = new Illuminate\\Database\\Capsule\\Manager();
    $c->addConnection([
      'driver' => $_ENV['DB_CONNECTION'] ?? 'mysql',
      'host' => $_ENV['DB_HOST'] ?? 'localhost',
      'port' => $_ENV['DB_PORT'] ?? '3306',
      'database' => $_ENV['DB_DATABASE'] ?? 'dotk_admin',
      'username' => $_ENV['DB_USERNAME'] ?? 'root',
      'password' => $_ENV['DB_PASSWORD'] ?? '',
      'charset' => 'utf8mb4',
    ]);
    $c->setAsGlobal();
    $c->bootEloquent();
    $today = Carbon\\Carbon::today();
    $b = App\\Models\\Booking::create([
      'reference' => App\\Models\\Booking::generateReference(),
      'property_id' => (int) $input['propertyId'],
      'check_in' => $today->format('Y-m-d'),
      'check_out' => $today->copy()->addDay()->format('Y-m-d'),
      'nights' => 1,
      'price_per_day' => 2500.00,
      'total_amount' => 2500.00,
      'guest_name' => 'Near Term Guest',
      'phone' => '+919876543211',
      'email' => $input['email'],
      'guests_count' => 1,
      'status' => App\\Models\\Booking::STATUS_CONFIRMED,
      'payment_method' => 'offline',
      'verified_at' => Carbon\\Carbon::now(),
    ]);
    echo json_encode(['id' => $b->id, 'reference' => $b->reference]);
    `,
    { propertyId, email }
  );
}

/**
 * Minimal in-process SMTP server so PHPMailer delivers OTP emails locally
 * without requiring Mailpit or external SMTP credentials.
 */
function startSmtpSink() {
  const messages = [];
  const server = net.createServer((socket) => {
    let buffer = '';
    let inData = false;
    let dataBuffer = '';

    socket.write('220 127.0.0.1 ESMTP TestSink\r\n');

    socket.on('data', (chunk) => {
      buffer += chunk.toString('utf8');

      while (true) {
        if (inData) {
          const endIdx = buffer.indexOf('\r\n.\r\n');
          if (endIdx === -1) {
            break;
          }
          dataBuffer += buffer.slice(0, endIdx);
          buffer = buffer.slice(endIdx + 5);
          inData = false;
          messages.push(dataBuffer.replace(/\r\n\.\./g, '\r\n.'));
          dataBuffer = '';
          socket.write('250 2.0.0 OK\r\n');
        } else {
          const lineEnd = buffer.indexOf('\r\n');
          if (lineEnd === -1) {
            break;
          }
          const line = buffer.slice(0, lineEnd);
          buffer = buffer.slice(lineEnd + 2);
          const upper = line.toUpperCase();

          if (upper.startsWith('EHLO')) {
            socket.write('250-127.0.0.1\r\n250 SIZE 10485760\r\n');
          } else if (upper.startsWith('HELO')) {
            socket.write('250 127.0.0.1\r\n');
          } else if (upper.startsWith('MAIL FROM') || upper.startsWith('RCPT TO') || upper === 'RSET' || upper === 'NOOP') {
            socket.write('250 OK\r\n');
          } else if (upper === 'DATA') {
            inData = true;
            dataBuffer = '';
            socket.write('354 End data with <CR><LF>.<CR><LF>\r\n');
          } else if (upper === 'QUIT') {
            socket.write('221 Bye\r\n');
            socket.end();
            break;
          } else {
            socket.write('250 OK\r\n');
          }
        }
      }
    });
  });

  return new Promise((resolve) => {
    server.listen(0, '0.0.0.0', () => {
      const addr = server.address();
      resolve({
        port: typeof addr === 'object' && addr ? addr.port : 0,
        messages,
        close: () => new Promise((res) => server.close(() => res())),
      });
    });
  });
}

function decodeMimeOtp(rawEmail) {
  const unfolded = rawEmail
    .replace(/=\r?\n/g, '')
    .replace(/=([0-9A-F]{2})/gi, (_, hex) => String.fromCharCode(parseInt(hex, 16)));
  const textOnly = unfolded.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');
  const match = textOnly.match(/\b(\d{6})\b/);
  return match ? match[1] : null;
}

function futureDate(daysAhead) {
  const d = new Date();
  d.setUTCDate(d.getUTCDate() + daysAhead);
  return d.toISOString().split('T')[0];
}

function createEphemeralSuperAdmin(username, password) {
  return runDbHelper(
    `
    $input = json_decode(stream_get_contents(STDIN), true);
    require $adminDir . '/vendor/autoload.php';
    Dotenv\\Dotenv::createImmutable($adminDir)->safeLoad();
    $c = new Illuminate\\Database\\Capsule\\Manager();
    $c->addConnection([
      'driver' => $_ENV['DB_CONNECTION'] ?? 'mysql',
      'host' => $_ENV['DB_HOST'] ?? 'localhost',
      'port' => $_ENV['DB_PORT'] ?? '3306',
      'database' => $_ENV['DB_DATABASE'] ?? 'dotk_admin',
      'username' => $_ENV['DB_USERNAME'] ?? 'root',
      'password' => $_ENV['DB_PASSWORD'] ?? '',
      'charset' => 'utf8mb4',
    ]);
    $c->setAsGlobal();
    $c->bootEloquent();
    $u = new App\\Models\\User();
    $u->username = $input['username'];
    $u->email = $input['username'] . '@example.com';
    $u->password = $input['password'];
    $u->full_name = 'E2E Ephemeral Super Admin';
    $u->role = 'super_admin';
    $u->is_active = true;
    $u->save();
    echo json_encode(['id' => $u->id, 'username' => $u->username]);
    `,
    { username, password }
  );
}

async function loginBrowserWithToken(page, request, token) {
  const me = await request.get('/admin/api/auth/me', {
    headers: { Authorization: `Bearer ${token}` },
  });
  const user = (await me.json()).user;

  await page.goto('/admin/');
  await page.evaluate(
    ([t, u]) => {
      localStorage.setItem('dotk_admin_token', t);
      localStorage.setItem('dotk_admin_user', JSON.stringify(u));
    },
    [token, user]
  );
}

test.describe('Online Booking Module E2E', () => {
  let settingsSnapshot;
  let smtpSink;
  let superToken;

  const createdPropertyIds = [];
  const createdBookingRefs = [];
  const createdBookingIds = [];
  const createdUserIds = [];
  const testEmails = [];

  test.beforeAll(async ({ playwright, baseURL }) => {
    const normalizedBaseUrl = (baseURL || '').replace(/\/+$/, '');
    if (!IS_LOCAL_TARGET || normalizedBaseUrl !== LOCAL_BASE_URL) {
      return;
    }

    const canUseLocalDb = fs.existsSync(path.join(ADMIN_DIR, '.env'));
    if (canUseLocalDb) {
      settingsSnapshot = snapshotSettings();
    }
    smtpSink = await startSmtpSink();

    const req = await playwright.request.newContext({ baseURL, ignoreHTTPSErrors: true });
    if (ADMIN_USER && ADMIN_PASS) {
      superToken = await getToken(req);
    } else if (canUseLocalDb) {
      const ephUser = `e2e_sa_${Date.now()}`;
      const ephPass = crypto.randomBytes(12).toString('hex');
      const created = createEphemeralSuperAdmin(ephUser, ephPass);
      createdUserIds.push(created.id);
      const loginRes = await req.post('/admin/api/auth/login', {
        data: { username: ephUser, password: ephPass },
      });
      expect(loginRes.status()).toBe(200);
      superToken = (await loginRes.json()).token;
    }

    if (superToken) {
      const smtpHost = baseURL && baseURL.includes('kashmirtourismofficial.test')
        ? 'host.docker.internal'
        : '127.0.0.1';
      const settingsRes = await req.put('/admin/api/booking-settings', {
        headers: { Authorization: `Bearer ${superToken}` },
        data: {
          clear_smtp_password: true,
          settings: {
            module_enabled: true,
            offline_payment_enabled: false,
            smtp_host: smtpHost,
            smtp_port: smtpSink.port,
            smtp_encryption: 'none',
            smtp_username: '',
            smtp_password: '',
            mail_from_address: 'bookings-e2e@example.com',
            mail_from_name: 'DOTK E2E Bookings',
            guest_min_lead_days: 1,
          },
        },
      });
      expect(settingsRes.status()).toBe(200);
    }
    await req.dispose();
  });

  test.afterAll(async () => {
    if (!IS_LOCAL_TARGET) {
      return;
    }
    if (smtpSink) {
      await smtpSink.close();
    }
    if (settingsSnapshot) {
      restoreAndCleanup({
        settings: settingsSnapshot.settings,
        maxAuditId: settingsSnapshot.maxAuditId,
        propertyIds: createdPropertyIds,
        bookingRefs: createdBookingRefs,
        bookingIds: createdBookingIds,
        userIds: createdUserIds,
        emails: testEmails,
      });
    }
  });

  test('rejects unauthenticated requests on protected booking endpoints with 401', async ({ request }) => {
    for (const url of [
      '/admin/api/properties',
      '/admin/api/bookings',
      '/admin/api/booking-settings',
      '/admin/api/bookings/1/files/id_proof',
    ]) {
      const res = await request.get(url);
      expect(res.status(), `expected 401 for ${url}`).toBe(401);
    }
  });

  test('public pages hide booking UI when module_enabled is false', async ({ page, request }) => {
    test.skip(!superToken, 'Admin credentials not available');
    const auth = { Authorization: `Bearer ${superToken}` };
    const setModule = (enabled) => request.put('/admin/api/booking-settings', {
      headers: auth,
      data: { settings: { module_enabled: enabled } },
    });
    try {
      expect((await setModule(false)).ok(), 'failed to disable module').toBeTruthy();
      for (const url of ['/properties.html', '/property.html?slug=any', '/booking-status.html']) {
        await page.goto(url);
        await expect(page.locator('#bookingUnavailable')).toBeVisible();
        await expect(page.locator('#bookingMain')).toBeHidden();
      }
    } finally {
      await setModule(true);
    }
  });

  test('enforces role permissions (403 for admin on settings, 403 for editor on properties/bookings)', async ({ request }) => {
    test.skip(!superToken, 'Admin credentials not available');

    const suffix = Date.now();
    const adminUser = `e2e_adm_${suffix}`;
    const editorUser = `e2e_ed_${suffix}`;
    const pass = 'E2eTest!12345';

    const authSuper = { Authorization: `Bearer ${superToken}` };

    const createAdmin = await request.post('/admin/api/users', {
      headers: authSuper,
      data: {
        username: adminUser,
        email: `${adminUser}@example.com`,
        password: pass,
        full_name: 'E2E Admin',
        role: 'admin',
      },
    });
    expect(createAdmin.status()).toBe(201);
    createdUserIds.push((await createAdmin.json()).user.id);

    const createEditor = await request.post('/admin/api/users', {
      headers: authSuper,
      data: {
        username: editorUser,
        email: `${editorUser}@example.com`,
        password: pass,
        full_name: 'E2E Editor',
        role: 'editor',
      },
    });
    expect(createEditor.status()).toBe(201);
    createdUserIds.push((await createEditor.json()).user.id);

    const admLogin = await request.post('/admin/api/auth/login', {
      data: { username: adminUser, password: pass },
    });
    expect(admLogin.status()).toBe(200);
    const admToken = (await admLogin.json()).token;

    const edLogin = await request.post('/admin/api/auth/login', {
      data: { username: editorUser, password: pass },
    });
    expect(edLogin.status()).toBe(200);
    const edToken = (await edLogin.json()).token;

    expect((await request.get('/admin/api/properties', { headers: { Authorization: `Bearer ${admToken}` } })).status()).toBe(200);
    expect((await request.get('/admin/api/booking-settings', { headers: { Authorization: `Bearer ${admToken}` } })).status()).toBe(403);
    expect((await request.put('/admin/api/booking-settings', {
      headers: { Authorization: `Bearer ${admToken}` },
      data: { settings: { hold_hours: 12 } },
    })).status()).toBe(403);
    expect((await request.post('/admin/api/booking-settings/test-email', {
      headers: { Authorization: `Bearer ${admToken}` },
      data: { recipient: 'x@example.com' },
    })).status()).toBe(403);

    expect((await request.get('/admin/api/properties', { headers: { Authorization: `Bearer ${edToken}` } })).status()).toBe(403);
    expect((await request.get('/admin/api/bookings', { headers: { Authorization: `Bearer ${edToken}` } })).status()).toBe(403);
    expect((await request.get('/admin/api/booking-settings', { headers: { Authorization: `Bearer ${edToken}` } })).status()).toBe(403);
  });

  test('full browser booking flow through OTP, lookup/proof upload, admin verify & cancel rules', async ({ page, request }) => {
    test.skip(!superToken, 'Admin credentials not available');

    const unique = Date.now();
    const slug = `e2e-hut-${unique}`;
    const guestEmail = `guest-${unique}@example.com`;
    testEmails.push(guestEmail);

    const createPropRes = await request.post('/admin/api/properties', {
      headers: { Authorization: `Bearer ${superToken}` },
      data: {
        title: `E2E Alpine Hut ${unique}`,
        slug,
        type: 'tourist_hut',
        district: 'Srinagar',
        address: 'Cheshmashahi Road, Srinagar',
        description: 'Playwright verification property',
        price_per_day: 2500,
        capacity: 4,
        amenities: ['Wi-Fi', 'Heating'],
        is_available: true,
        min_stay_days: 1,
        max_stay_days: 7,
        advance_booking_days: 90,
        maintenance_days: 1,
        status: 'published',
      },
    });
    expect(createPropRes.status()).toBe(201);
    const property = (await createPropRes.json()).property;
    createdPropertyIds.push(property.id);

    // 1. Public listing (module_enabled is set to true earlier in this test)
    await page.goto('/properties.html');
    await expect(page.locator('#bookingMain')).toBeVisible();
    await page.selectOption('#districtFilter', 'Srinagar');
    await page.selectOption('#typeFilter', 'tourist_hut');
    const propCardLink = page.locator(`#propertiesGrid a[href*="slug=${slug}"]`).first();
    await expect(propCardLink).toBeVisible();
    await propCardLink.click();

    // 2. Property detail & full browser booking form + OTP email capture
    await page.waitForURL(new RegExp(`slug=${slug}`));
    await expect(page.locator('#propertyTitle')).toContainText(`E2E Alpine Hut ${unique}`);

    const checkIn = futureDate(10);
    const checkOut = futureDate(12);
    await page.fill('#checkIn', checkIn);
    await page.fill('#checkOut', checkOut);
    await expect(page.locator('#totalEstimate')).toContainText('5,000');

    await page.fill('#guestName', 'Playwright Guest');
    await page.fill('#guestPhone', '+919876543210');
    await page.fill('#guestEmail', guestEmail);
    await page.fill('#guestsCount', '2');
    await page.fill('#bookingPurpose', 'Official Playwright check');
    await page.setInputFiles('#idProof', {
      name: 'id-proof.pdf',
      mimeType: 'application/pdf',
      buffer: makePdf(1024),
    });

    const msgCountBefore = smtpSink.messages.length;
    await page.click('#sendOtpBtn');
    await expect(page.locator('#otpRow')).toBeVisible();

    await expect.poll(() => smtpSink.messages.length, { timeout: 10000 }).toBeGreaterThan(msgCountBefore);
    const otpCode = decodeMimeOtp(smtpSink.messages[smtpSink.messages.length - 1]);
    expect(otpCode).toMatch(/^\d{6}$/);

    await page.fill('#otpCode', /** @type {string} */ (otpCode));
    await page.click('#bookNowBtn');

    const confirmation = page.locator('#bookingConfirmation');
    await expect(confirmation).toBeVisible({ timeout: 10000 });
    await expect(confirmation).toContainText('Booking Created!');
    const confirmText = await confirmation.innerText();
    const refMatch = confirmText.match(/BK-[A-Z0-9]{5}-[A-Z0-9]{5}/);
    expect(refMatch).not.toBeNull();
    const bookingRef = /** @type {string} */ (refMatch[0]);
    createdBookingRefs.push(bookingRef);

    // 3. Status lookup & payment proof upload -> transitions to Processing
    await page.goto(`/booking-status.html?ref=${encodeURIComponent(bookingRef)}`);
    await page.fill('#lookupRef', bookingRef);
    await page.fill('#lookupEmail', guestEmail);
    await page.click('#lookupForm button[type="submit"]');

    const statusCard = page.locator('#bookingStatusCard');
    await expect(statusCard).toBeVisible();
    await expect(statusCard).toContainText('Pending Payment');

    await page.fill('#paymentReference', `UTR-E2E-${unique}`);
    await page.setInputFiles('#paymentProofFile', {
      name: 'receipt.pdf',
      mimeType: 'application/pdf',
      buffer: makePdf(1024),
    });
    await page.click('#sendProofBtn');
    await expect(statusCard).toContainText('Processing', { timeout: 10000 });

    // Look up created booking ID via admin API
    const listRes = await request.get(`/admin/api/bookings?search=${encodeURIComponent(bookingRef)}`, {
      headers: { Authorization: `Bearer ${superToken}` },
    });
    expect(listRes.status()).toBe(200);
    const bookingRow = (await listRes.json()).bookings.find((b) => b.reference === bookingRef);
    expect(bookingRow).toBeTruthy();

    // 4. Admin login, verify -> Confirmed, and cancel >= 1 day
    await loginBrowserWithToken(page, request, superToken);
    page.on('dialog', (dialog) => dialog.accept());

    await page.goto(`/admin/bookings/${bookingRow.id}`);
    await expect(page.locator('#statusBadge')).toContainText('Processing', { timeout: 10000 });
    await page.click('#verifyBtn');
    await expect(page.locator('#statusBadge')).toContainText('Confirmed', { timeout: 10000 });

    // 5. Verify < 1 day cancel block on a same-day confirmed booking (both UI button and API 422)
    const nearEmail = `near-${unique}@example.com`;
    testEmails.push(nearEmail);
    const nearBooking = createNearTermConfirmedBooking(property.id, nearEmail);
    createdBookingIds.push(nearBooking.id);

    const nearCancelApi = await request.post(`/admin/api/bookings/${nearBooking.id}/cancel`, {
      headers: { Authorization: `Bearer ${superToken}` },
      data: { reason: 'Should fail within 1 day' },
    });
    expect(nearCancelApi.status()).toBe(422);

    await page.goto(`/admin/bookings/${nearBooking.id}`);
    await expect(page.locator('#statusBadge')).toContainText('Confirmed', { timeout: 10000 });
    await expect(page.locator('#cancelBtn')).toBeDisabled();

    // 6. Cancel main booking (>= 1 day away) with reason -> Cancelled
    await page.goto(`/admin/bookings/${bookingRow.id}`);
    await expect(page.locator('#cancelBtn')).toBeEnabled({ timeout: 10000 });
    await page.fill('#cancelReason', 'Playwright end-to-end cancellation test');
    await page.fill('#refundNote', 'Offline refund scheduled');
    await page.click('#cancelBtn');
    await expect(page.locator('#statusBadge')).toContainText('Cancelled', { timeout: 10000 });
  });

  test('OTP endpoint returns 429 after exceeding per-email rate limit', async ({ request }) => {
    const email = `ratelimit-${Date.now()}@example.com`;
    testEmails.push(email);

    for (let i = 0; i < 5; i++) {
      const res = await request.post('/admin/api/public/bookings/otp', {
        data: { email },
      });
      expect(res.status(), `attempt ${i + 1} should succeed`).toBe(200);
    }

    const limited = await request.post('/admin/api/public/bookings/otp', {
      data: { email },
    });
    expect(limited.status()).toBe(429);
    expect(limited.headers()['retry-after']).toBeTruthy();
  });
});
