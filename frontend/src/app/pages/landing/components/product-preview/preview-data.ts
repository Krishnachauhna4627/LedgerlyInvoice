import { IconName } from '../../../../shared/components/icon/icons';
import { DisplayStatus } from '../../../../core/data/models';

// Sample figures for the landing page dashboard mockup (mirrors pages/dashboard).
export type PreviewTone = 'indigo' | 'orange' | 'green';

export interface PreviewTile {
  label: string;
  value: string;
  note?: string;
  icon: IconName;
  tone: PreviewTone;
  // Sales and purchases tiles also show a sparkline and the change from last period.
  change?: string;
  up?: boolean;
  series?: number[];
}

export const PREVIEW_NAV: { label: string; icon: IconName; badge?: number }[] = [
  { label: 'Dashboard', icon: 'layout' },
  { label: 'Sale Invoice', icon: 'file-text', badge: 18 },
  { label: 'Receipts', icon: 'rupee' },
  { label: 'Purchases', icon: 'receipt' },
  { label: 'Payments', icon: 'send' },
  { label: 'Ledgers/Edit party details', icon: 'users' },
  { label: 'Products/Services', icon: 'box' },
  { label: 'Reports', icon: 'bar-chart' },
  { label: 'Business Details', icon: 'settings' },
  { label: 'Plan', icon: 'wallet' },
];

export const PREVIEW_TILES: PreviewTile[] = [
  {
    label: 'Sales this month', value: '₹2,48,500', note: '18 invoices', change: '+12.4%', up: true,
    icon: 'rupee', tone: 'indigo', series: [140, 160, 190, 170, 210, 248],
  },
  {
    label: 'Purchase this month', value: '₹1,50,200', note: '9 purchase invoices', change: '-4.2%', up: false,
    icon: 'shopping-bag', tone: 'orange', series: [95, 110, 120, 140, 157, 150],
  },
  { label: 'Customers / vendors', value: '42', note: '31 customers · 11 vendors', icon: 'users', tone: 'indigo' },
  { label: 'Products/Services', value: '64', icon: 'box', tone: 'indigo' },
];

// Sales vs purchases for the last six months, in ₹ thousands.
export const PREVIEW_TREND = [
  { month: 'Jul', sales: 140, purchases: 95 },
  { month: 'Aug', sales: 160, purchases: 110 },
  { month: 'Sept', sales: 190, purchases: 120 },
  { month: 'Oct', sales: 170, purchases: 140 },
  { month: 'Nov', sales: 210, purchases: 157 },
  { month: 'Dec', sales: 248, purchases: 150 },
];
export const PREVIEW_TREND_TOP = 250;

export const PREVIEW_INVOICES: {
  number: string; party: string; amount: string; status: DisplayStatus; product: string; date: string;
}[] = [
  { number: 'INV-2026-0042', party: 'ABC Traders', amount: '₹60,180', status: 'paid', product: '3 products/services', date: '18 Dec 2026' },
  { number: 'INV-2026-0041', party: 'Sharma Electronics', amount: '₹24,780', status: 'unpaid', product: '1 product/service', date: '15 Dec 2026' },
  { number: 'INV-2026-0040', party: 'Punjab Steel Co.', amount: '₹41,300', status: 'overdue', product: '2 products/services', date: '02 Dec 2026' },
];

// Sparkline paths in a 64×28 box, like the dashboard's stat tiles.
export function sparkPaths(values: number[]): { line: string; area: string } {
  const w = 64;
  const h = 28;
  const max = Math.max(...values);
  const min = Math.min(...values);
  const span = max - min || 1;
  const line = values
    .map((v, i) => `${i ? 'L' : 'M'}${((i / (values.length - 1)) * w).toFixed(1)},${(h - 2 - ((v - min) / span) * (h - 6)).toFixed(1)}`)
    .join(' ');
  return { line, area: `${line} L${w},${h} L0,${h} Z` };
}
