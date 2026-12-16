// Shared offline payment proof upload, used by the booking confirmation and the status page.
// The email is sent in the request body, never in the URL.
async function submitBookingPaymentProof({ reference, email, utr, file }) {
  const formData = new FormData();
  formData.append('email', email);
  formData.append('payment_reference', utr);
  if (file) {
    formData.append('payment_proof', file);
  }

  let res;
  try {
    res = await fetch(`/admin/api/public/bookings/${encodeURIComponent(reference)}/proof`, {
      method: 'POST',
      body: formData
    });
  } catch (err) {
    return { ok: false, error: 'Network error while uploading payment proof.' };
  }

  let data = {};
  try {
    data = await res.json();
  } catch (err) {
    data = {};
  }

  if (!res.ok || !data.success) {
    return { ok: false, error: data.error || 'Failed to upload payment proof.' };
  }

  return { ok: true };
}
