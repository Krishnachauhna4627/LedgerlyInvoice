import { inject } from '@angular/core';
import { Router, Routes } from '@angular/router';
import { adminGuard, authGuard, guestGuard, paidGuard, planGuard } from './core/auth/auth.guards';

const page = (title: string) => `${title} — Gogna`;

export const routes: Routes = [
  { path: '', pathMatch: 'full', loadComponent: () => import('./pages/landing/landing').then((m) => m.Landing) },
  {
    path: 'login',
    canActivate: [guestGuard],
    title: page('Log in'),
    loadComponent: () => import('./pages/auth/auth').then((m) => m.Auth),
  },
  // Link in the "Forgot password" email. No guard: it works even if someone is logged in on this browser.
  {
    path: 'reset-password',
    title: page('Reset password'),
    data: { mode: 'reset' },
    loadComponent: () => import('./pages/auth/auth').then((m) => m.Auth),
  },
  // Logged-in area: every child page renders inside the sidebar shell. planGuard loads the company's plan;
  // without one a company gets the Free plan's pages. Admin accounts need no plan.
  {
    path: '',
    canActivate: [authGuard],
    canActivateChild: [planGuard],
    loadComponent: () => import('./layout/app-shell/app-shell').then((m) => m.AppShell),
    children: [
      {
        path: 'plans',
        title: page('Plans'),
        loadComponent: () => import('./pages/plans/plans').then((m) => m.Plans),
      },
      {
        path: 'dashboard',
        title: page('Dashboard'),
        loadComponent: () => import('./pages/dashboard/dashboard').then((m) => m.Dashboard),
      },
      {
        path: 'invoices',
        title: page('Sale Invoices'),
        loadComponent: () => import('./pages/invoices/invoices').then((m) => m.Invoices),
      },
      {
        path: 'invoices/new',
        title: page('New invoice'),
        loadComponent: () => import('./pages/invoice-editor/invoice-editor').then((m) => m.InvoiceEditor),
      },
      {
        path: 'invoices/print',
        title: page('Print invoices'),
        loadComponent: () => import('./pages/invoice-print/invoice-print').then((m) => m.InvoicePrint),
      },
      {
        path: 'invoices/:id/edit',
        title: page('Edit invoice'),
        loadComponent: () => import('./pages/invoice-editor/invoice-editor').then((m) => m.InvoiceEditor),
      },
      {
        path: 'invoices/:id',
        title: page('Sale Invoice'),
        loadComponent: () => import('./pages/invoice-view/invoice-view').then((m) => m.InvoiceView),
      },
      {
        path: 'receipts',
        title: page('Receipts'),
        loadComponent: () => import('./pages/receipts/receipts').then((m) => m.Receipts),
      },
      {
        path: 'purchases',
        canActivate: [paidGuard],
        data: { paidFeature: 'Purchases' },
        title: page('Purchases'),
        loadComponent: () => import('./pages/purchases/purchases').then((m) => m.Purchases),
      },
      {
        path: 'purchases/new',
        canActivate: [paidGuard],
        data: { paidFeature: 'Purchases' },
        title: page('New purchase'),
        loadComponent: () => import('./pages/purchase-editor/purchase-editor').then((m) => m.PurchaseEditor),
      },
      {
        path: 'purchases/:id/edit',
        canActivate: [paidGuard],
        data: { paidFeature: 'Purchases' },
        title: page('Edit purchase'),
        loadComponent: () => import('./pages/purchase-editor/purchase-editor').then((m) => m.PurchaseEditor),
      },
      {
        path: 'payments',
        canActivate: [paidGuard],
        data: { paidFeature: 'Payments' },
        title: page('Payments'),
        loadComponent: () => import('./pages/payments/payments').then((m) => m.Payments),
      },
      // Cash & Bank is a tab of Business Details now; keep old links working.
      { path: 'cash-bank', redirectTo: () => inject(Router).parseUrl('/settings?tab=cash-bank') },
      {
        path: 'clients',
        title: page('Ledgers/Party Detail'),
        loadComponent: () => import('./pages/clients/clients').then((m) => m.Clients),
      },
      {
        path: 'clients/:id',
        canActivate: [paidGuard],
        data: { paidFeature: 'The party ledger' },
        title: page('Party ledger'),
        loadComponent: () => import('./pages/client-ledger/client-ledger').then((m) => m.ClientLedger),
      },
      {
        path: 'items',
        title: page('Products/Services'),
        loadComponent: () => import('./pages/items/items').then((m) => m.Items),
      },
      {
        path: 'items/:id',
        canActivate: [paidGuard],
        data: { paidFeature: 'The stock ledger' },
        title: page('Stock ledger'),
        loadComponent: () => import('./pages/item-ledger/item-ledger').then((m) => m.ItemLedger),
      },
      {
        path: 'reports',
        canActivate: [paidGuard],
        data: { paidFeature: 'Reports' },
        title: page('Reports'),
        loadComponent: () => import('./pages/reports/reports').then((m) => m.Reports),
      },
      {
        path: 'settings',
        title: page('Business Details'),
        loadComponent: () => import('./pages/settings/settings').then((m) => m.Settings),
      },
      // Super user only.
      {
        path: 'admin/users',
        canActivate: [adminGuard],
        title: page('Users'),
        loadComponent: () => import('./pages/admin-users/admin-users').then((m) => m.AdminUsers),
      },
      {
        path: 'admin/users/:id',
        canActivate: [adminGuard],
        title: page('User'),
        loadComponent: () => import('./pages/admin-user-detail/admin-user-detail').then((m) => m.AdminUserDetail),
      },
      {
        path: 'admin/invoices/:id',
        canActivate: [adminGuard],
        title: page('Invoice'),
        loadComponent: () => import('./pages/admin-invoice-view/admin-invoice-view').then((m) => m.AdminInvoiceView),
      },
    ],
  },
  { path: '**', redirectTo: '' },
];
