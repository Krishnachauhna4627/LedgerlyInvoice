import { AbstractControl, ValidationErrors } from '@angular/forms';

// Same limits as the server's opening balances: at most ₹9,99,99,99,999 either way, 2 decimals.
export function openingAmountValidator(control: AbstractControl): ValidationErrors | null {
  const value = control.value;
  if (value === null || value === '') return null;
  const n = Number(value);
  if (Math.abs(n) > 9_999_999_999) return { range: true };
  return Math.round(n * 100) / 100 !== n ? { decimals: true } : null;
}

export function openingAmountMessage(errors: ValidationErrors): string {
  if (errors['server']) return errors['server'];
  return errors['range'] ? 'Amount is too large.' : 'Amount can have at most 2 decimals.';
}

// At most `places` decimals (the server refuses more instead of rounding them away).
export function maxDecimals(places: number) {
  return (control: AbstractControl): ValidationErrors | null => {
    const value = control.value;
    if (value === null || value === '' || !Number.isFinite(Number(value))) return null;
    const n = Number(value);
    const factor = 10 ** places;
    return Math.abs(Math.round(n * factor) / factor - n) > 1e-9 ? { decimals: true } : null;
  };
}
