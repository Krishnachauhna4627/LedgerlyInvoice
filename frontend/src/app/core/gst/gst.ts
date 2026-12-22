// Live-preview copy of backend/src/lib/gst.js. The server recalculates on save; keep the two in step.

// Rounds to paise, an exact half going up (39,547.645 → 39,547.65): writing the value with 6 decimals first removes
// binary noise. Line amounts don't depend on it (see calculateLine()). Same as Gst::round2() on the server.
export const round2 = (value: number): number => Math.floor(Number(value.toFixed(6) + 'e2') + 0.5) / 100;

export type DiscountType = 'percent' | 'amount';

export interface LineInput {
  quantity: number;
  unitPrice: number;
  gstRate: number;
  // Optional line discount: a % of quantity × rate, or rupees off the line (invoices only).
  discountType?: DiscountType;
  discountValue?: number;
}

export interface LineAmounts {
  // Rupees taken off quantity × rate; GST is on what is left (taxableAmount).
  discountAmount: number;
  taxableAmount: number;
  cgst: number;
  sgst: number;
  igst: number;
  totalTax: number;
  lineTotal: number;
}

export interface InvoiceTotals {
  // Sum of line discounts; subTotal is already after them.
  totalDiscount: number;
  subTotal: number;
  totalCgst: number;
  totalSgst: number;
  totalIgst: number;
  totalTax: number;
  grandTotal: number;
}

// GST is calculated whenever our business has a GSTIN, whether or not the party (customer on a sale, vendor on
// a purchase) has one. Without our GSTIN the document carries no GST at all. Same rule as Gst::applies() on the server.
export const gstApplies = (ourGstin: string | null | undefined): boolean => !!ourGstin?.trim();

// Discount in rupees, never more than the line's amount. Same as Gst::lineDiscount() on the server.
export function lineDiscount(line: Pick<LineInput, 'discountType' | 'discountValue'>, gross: number): number {
  const value = Number(line.discountValue) || 0;
  if (value <= 0 || gross <= 0) return 0;
  const discount = line.discountType === 'amount' ? round2(value) : round2((gross * value) / 100);
  return Math.min(discount, gross);
}

// calculateLine() in whole numbers (BigInt: quantity in thousandths, rates and percentages in hundredths, amounts in
// paise, each step rounded half up), exact at any allowed size; floats lose the last decimals of quantity × rate
// above about ₹100 crore. Null for values it can't hold exactly. Same as Gst::calculateLineInPaise() on the server.
function calculateLineInPaise(line: LineInput, isInterState: boolean, reverseCharge: boolean): LineAmounts | null {
  const scaled = (value: unknown, scale: number): bigint | null => {
    const n = (Number(value) || 0) * scale;
    const i = Math.round(n);
    return n >= 0 && n < 1e15 && Math.abs(n - i) < 1e-6 * Math.max(1, Math.abs(n)) ? BigInt(i) : null;
  };
  const quantity = scaled(line.quantity, 1000);
  const price = scaled(line.unitPrice, 100);
  const rate = scaled(line.gstRate, 100);
  const value = scaled(line.discountValue ?? 0, 100);
  if (quantity === null || price === null || rate === null || value === null) return null;
  const gross = (quantity * price + 500n) / 1000n;
  if (gross > 10n ** 16n) return null;
  let discount = 0n;
  if (value > 0n && gross > 0n) {
    discount = line.discountType === 'amount' ? value : (gross * value + 5000n) / 10000n;
    if (discount > gross) discount = gross;
  }
  const taxable = gross - discount;
  const tax = reverseCharge ? 0n : (taxable * rate + 5000n) / 10000n;
  const cgst = isInterState ? 0n : (tax + 1n) / 2n;
  const sgst = isInterState ? 0n : tax - cgst;
  const rupees = (paise: bigint): number => Number(paise) / 100;
  return {
    discountAmount: rupees(discount),
    taxableAmount: rupees(taxable),
    cgst: rupees(cgst),
    sgst: rupees(sgst),
    igst: isInterState ? rupees(tax) : 0,
    totalTax: rupees(tax),
    lineTotal: rupees(taxable + tax),
  };
}

// GST is on the amount after discount. Under reverse charge no GST is added: the taxable amount is the final amount.
export function calculateLine(line: LineInput, isInterState: boolean, reverseCharge = false): LineAmounts {
  const exact = calculateLineInPaise(line, isInterState, reverseCharge);
  if (exact) return exact;
  const gross = round2((Number(line.quantity) || 0) * (Number(line.unitPrice) || 0));
  const discountAmount = lineDiscount(line, gross);
  const taxableAmount = round2(gross - discountAmount);
  const totalTax = reverseCharge ? 0 : round2((taxableAmount * (Number(line.gstRate) || 0)) / 100);
  const cgst = isInterState ? 0 : round2(totalTax / 2);
  const sgst = isInterState ? 0 : round2(totalTax - cgst);
  const igst = isInterState ? totalTax : 0;
  return { discountAmount, taxableAmount, cgst, sgst, igst, totalTax, lineTotal: round2(taxableAmount + totalTax) };
}

// Every line's amounts. Every other line whose tax has an odd paisa gives it to SGST instead of CGST, so the
// CGST and SGST totals stay within a paisa of each other (same as Gst::calculateLines()).
export function calculateLines(lines: LineInput[], isInterState: boolean, reverseCharge = false, applies = true): LineAmounts[] {
  let odd = 0;
  return lines.map((line) => {
    const a = calculateLine(applies ? line : { ...line, gstRate: 0 }, isInterState, reverseCharge);
    return a.cgst !== a.sgst && odd++ % 2 === 1 ? { ...a, cgst: a.sgst, sgst: a.cgst } : a;
  });
}

export function calculateInvoice(
  lines: LineInput[],
  sellerStateCode: string | null,
  placeOfSupplyCode: string | null,
  reverseCharge = false,
  // false: no GST on any line (see gstApplies()).
  applies = true,
): { isInterState: boolean; lines: LineAmounts[]; totals: InvoiceTotals } {
  // Without both codes we can't tell; treat as intra-state like the server does when they match.
  const isInterState = !!sellerStateCode && !!placeOfSupplyCode && sellerStateCode !== placeOfSupplyCode;
  const amounts = calculateLines(lines, isInterState, reverseCharge, applies);
  const sum = (key: keyof LineAmounts) => round2(amounts.reduce((total, a) => total + a[key], 0));
  const subTotal = sum('taxableAmount');
  const totalTax = sum('totalTax');
  return {
    isInterState,
    lines: amounts,
    totals: {
      totalDiscount: sum('discountAmount'),
      subTotal,
      totalCgst: sum('cgst'),
      totalSgst: sum('sgst'),
      totalIgst: sum('igst'),
      totalTax,
      grandTotal: round2(subTotal + totalTax),
    },
  };
}
