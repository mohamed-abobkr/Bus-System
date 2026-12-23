<?php
// POST books the selected seat, GET returns the student's latest receipt
require 'api/helpers.php';
$userId = requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $query = db()->prepare(
        'SELECT k.*, b.name AS bus, t.departure, t.return_time
         FROM bookings k
         JOIN trips t ON t.id = k.trip_id
         JOIN buses b ON b.id = t.bus_id
         WHERE k.user_id = ? ORDER BY k.id DESC LIMIT 1'
    );
    $query->execute([$userId]);
    reply(['ok' => true, 'booking' => $query->fetch() ?: null]);
}

$data = input();
$method = text($data, 'paymentMethod');
$rules = ['paymentMethod' => ['/^(InstaPay|Visa|Cash)$/', 'Choose a payment method.']];
if ($method === 'InstaPay') {
    $rules['instapayUser'] = ['/^([\w.-]+@instapay|01[0125]\d{8})$/', 'Use name@instapay or an 11-digit mobile number.'];
} elseif ($method === 'Visa') {
    $rules['cardNumber'] = ['/^(\d{4} ?){3}\d{4}$/', 'Card number must be 16 digits.'];
    $rules['cardExpiry'] = ['/^(0[1-9]|1[0-2])\/\d{2}$/', 'Expiry must be MM/YY.'];
    $rules['cardCvv'] = ['/^\d{3}$/', 'CVV must be 3 digits.'];
}
$errors = check($data, $rules);
if ($method === 'Visa' && !isset($errors['cardExpiry'])) {
    [$month, $year] = explode('/', text($data, 'cardExpiry'));
    if ("20$year$month" < date('Ym')) {
        $errors['cardExpiry'] = 'This card has expired.';
    }
}
if ($errors) {
    fail('Please fix the highlighted fields.', $errors);
}

$choice = $_SESSION['trip'] ?? null;
$trip = null;
foreach ($choice ? findTrips($choice) : [] as $match) {
    if ((int) $match['id'] === ($_SESSION['trip_id'] ?? 0)) {
        $trip = $match;
    }
}
if (!$trip) {
    fail('Please select an available bus before paying.');
}

if (in_array($choice['tripDate'], bookedDates($userId), true)) {
    fail('You already booked this date. Please customize a new trip.');
}

// Transaction: the seat count and the booking change together or not at all
db()->beginTransaction();
$seat = db()->prepare('UPDATE trips SET seats_left = seats_left - 1 WHERE id = ? AND seats_left > 0');
$seat->execute([$trip['id']]);
if (!$seat->rowCount()) {
    db()->rollBack();
    fail('Sorry, the last seat was just taken.');
}
db()->prepare('INSERT INTO bookings (user_id, trip_id, trip_date, week_days, pickup, uni_point, payment_method, price) VALUES (?,?,?,?,?,?,?,?)')
    ->execute([$userId, $trip['id'], $choice['tripDate'] ?: null, implode(',', $choice['days']) ?: null,
        $choice['pickupLocation'], $choice['uniLocation'], $method, $trip['price']]);
db()->commit();

unset($_SESSION['trip_id']); // stops a double click from booking twice
reply(['ok' => true]);
