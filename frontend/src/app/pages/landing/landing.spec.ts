import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { Landing } from './landing';

describe('Landing', () => {
  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [Landing],
      providers: [provideRouter([])],
    }).compileComponents();
  });

  it('renders the hero headline', async () => {
    const fixture = TestBed.createComponent(Landing);
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;
    const headline = el.querySelector('h1')?.textContent ?? '';
    expect(headline).toContain('Tired of Manual Billing?');
    expect(headline).toContain('Switch to Free Digital Invoicing.');
  });

  it('renders all eight features', async () => {
    const fixture = TestBed.createComponent(Landing);
    await fixture.whenStable();
    const el = fixture.nativeElement as HTMLElement;
    const items = el.querySelectorAll('#features li');
    expect(items.length).toBe(8);
    const text = Array.from(items, (li) => li.textContent ?? '').join(' ');
    for (const title of ['Create Sale Bills', 'Customer & Vendor Ledgers', 'Purchase Reports', 'Stock Reports']) {
      expect(text).toContain(title);
    }
  });
});
