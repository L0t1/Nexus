/**
 * Format an amount in the merchant's currency, e.g. formatMoney(12.5, 'EUR') -> "€12.50".
 */
export function formatMoney(amount, currency = 'EUR') {
  const value = Number(amount || 0);
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value);
  } catch (e) {
    return `${value.toFixed(2)} ${currency}`;
  }
}
