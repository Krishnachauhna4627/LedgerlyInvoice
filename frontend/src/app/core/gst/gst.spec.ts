import { calculateInvoice, calculateLine, round2 } from './gst';

describe('calculateLine', () => {
  it('splits intra-state GST into equal CGST and SGST', () => {
    expect(calculateLine({ quantity: 1, unitPrice: 50000, gstRate: 18 }, false)).toEqual({
      discountAmount: 0,
      taxableAmount: 50000,
      cgst: 4500,
      sgst: 4500,
      igst: 0,
      totalTax: 9000,
      lineTotal: 59000,
    });
  });

  it('charges IGST for inter-state supply', () => {
    const line = calculateLine({ quantity: 2, unitPrice: 500, gstRate: 18 }, true);
    expect(line.igst).toBe(180);
    expect(line.cgst + line.sgst).toBe(0);
  });

  it('keeps CGST + SGST equal to the tax when halving leaves an odd paisa', () => {
    // 1.05 × 5% = 0.0525 → tax 0.05; halves 0.03 + 0.02
    const line = calculateLine({ quantity: 1, unitPrice: 1.05, gstRate: 5 }, false);
    expect(line.totalTax).toBe(0.05);
    expect(Math.round((line.cgst + line.sgst) * 100) / 100).toBe(0.05);
  });
});

describe('calculateInvoice', () => {
  const lines = [
    { quantity: 1, unitPrice: 50000, gstRate: 18 },
    { quantity: 2, unitPrice: 500, gstRate: 18 },
  ];

  it('totals an intra-state invoice', () => {
    const { isInterState, totals } = calculateInvoice(lines, '03', '03');
    expect(isInterState).toBe(false);
    expect(totals).toEqual({ totalDiscount: 0, subTotal: 51000, totalCgst: 4590, totalSgst: 4590, totalIgst: 0, totalTax: 9180, grandTotal: 60180 });
  });

  it('uses IGST when place of supply differs from the seller state', () => {
    const { isInterState, totals } = calculateInvoice(lines, '03', '07');
    expect(isInterState).toBe(true);
    expect(totals.totalIgst).toBe(9180);
    expect(totals.grandTotal).toBe(60180);
  });

  it('adds no GST under reverse charge: the taxable amount is the total', () => {
    const { lines: amounts, totals } = calculateInvoice(lines, '03', '07', true);
    expect(totals).toEqual({ totalDiscount: 0, subTotal: 51000, totalCgst: 0, totalSgst: 0, totalIgst: 0, totalTax: 0, grandTotal: 51000 });
    expect(amounts[0].lineTotal).toBe(50000);
  });
});

// Same cases as backend-php tests/unit/GstDiscountTest.php: the live preview must match what the server saves.
describe('line discount', () => {
  const line = (quantity: number, unitPrice: number, gstRate: number, discountType: 'percent' | 'amount', discountValue: number) => ({
    quantity, unitPrice, gstRate, discountType, discountValue,
  });

  it('takes a % discount off before GST', () => {
    expect(calculateLine(line(2, 500, 18, 'percent', 10), false)).toEqual({
      discountAmount: 100, taxableAmount: 900, cgst: 81, sgst: 81, igst: 0, totalTax: 162, lineTotal: 1062,
    });
  });

  it('takes a ₹ discount off before GST', () => {
    const l = calculateLine(line(3, 100, 12, 'amount', 50), true);
    expect([l.discountAmount, l.taxableAmount, l.igst, l.lineTotal]).toEqual([50, 250, 30, 280]);
  });

  it('rounds and never passes the line amount', () => {
    expect(calculateLine(line(1, 99.99, 0, 'percent', 33.333), false).discountAmount).toBe(33.33);
    expect(calculateLine(line(1, 100, 18, 'amount', 500), false).taxableAmount).toBe(0);
    expect(calculateLine(line(1, 100, 18, 'percent', 100), false).lineTotal).toBe(0);
  });

  it('leaves lines without a discount unchanged', () => {
    const l = calculateLine({ quantity: 2, unitPrice: 50, gstRate: 5 }, false);
    expect([l.discountAmount, l.taxableAmount, l.lineTotal]).toEqual([0, 100, 105]);
  });

  it('adds up discounts in the invoice totals', () => {
    const { totals } = calculateInvoice([line(1, 1000, 18, 'percent', 5), line(1, 200, 0, 'amount', 20)], '03', '03');
    expect(totals).toEqual({ totalDiscount: 70, subTotal: 1130, totalCgst: 85.5, totalSgst: 85.5, totalIgst: 0, totalTax: 171, grandTotal: 1301 });
  });
});

describe('rounding and the CGST / SGST split (same as the server)', () => {
  it('works out line amounts exactly, also above ₹100 crore', () => {
    expect(calculateLine({ quantity: 78452.5, unitPrice: 457554.47, gstRate: 0 }, false).taxableAmount).toBe(35896292057.68);
    expect(calculateLine({ quantity: 50, unitPrice: 79095.29, gstRate: 1 }, true).totalTax).toBe(39547.65);
  });

  it('rounds an exact half paisa up', () => {
    expect(round2(50 * 79095.29 * 0.01)).toBe(39547.65);
    expect(round2(91.55 * 32887.7)).toBe(3010868.94);
    expect(round2(1.005)).toBe(1.01);
    expect(round2(0.0054)).toBe(0.01);
  });

  it('keeps the CGST and SGST totals within a paisa on many lines', () => {
    const lines = Array.from({ length: 10 }, () => ({ quantity: 1, unitPrice: 10.05, gstRate: 18 }));
    const { totals } = calculateInvoice(lines, '03', '03');
    expect(totals.totalTax).toBe(18.1);
    expect(totals.totalCgst).toBe(9.05);
    expect(totals.totalSgst).toBe(9.05);
  });
});
