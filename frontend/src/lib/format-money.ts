const inr = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 });

/** "₹3,165" */
export function formatInr(amount: number): string {
  return inr.format(amount);
}

/** base_fare -> "Base fare" */
export function humanise(key: string): string {
  const s = key.replace(/_/g, ' ');
  return s.charAt(0).toUpperCase() + s.slice(1);
}
