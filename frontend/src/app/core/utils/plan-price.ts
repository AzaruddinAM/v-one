/** "₹4,990 / year", "AED 250 / month", "₹1,200 / 6 months". */
export function planPrice(price: string | number, currency: string, months: number): string {
  let amount: string;
  try {
    amount = new Intl.NumberFormat(currency === 'INR' ? 'en-IN' : 'en', { style: 'currency', currency, maximumFractionDigits: 2, minimumFractionDigits: 0 }).format(Number(price));
  } catch {
    amount = `${currency} ${Number(price).toFixed(2)}`;
  }
  return `${amount} / ${planInterval(months)}`;
}

export function planInterval(months: number): string {
  if (months === 1) return 'month';
  if (months === 12) return 'year';
  if (months % 12 === 0) return `${months / 12} years`;
  return `${months} months`;
}
