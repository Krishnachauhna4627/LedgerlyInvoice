import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { PartyType } from '../../../core/data/models';
import { ClientForm } from './client-form';

describe('ClientForm party type', () => {
  let http: HttpTestingController;

  function render(types?: PartyType[]) {
    TestBed.configureTestingModule({ imports: [ClientForm], providers: [provideHttpClient(), provideHttpClientTesting()] });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(ClientForm);
    if (types) fixture.componentRef.setInput('types', types);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const set = (id: string, value: string) => {
      const input = el.querySelector<HTMLInputElement | HTMLSelectElement>(`#${id}`)!;
      input.value = value;
      input.dispatchEvent(new Event(input instanceof HTMLSelectElement ? 'change' : 'input'));
      fixture.detectChanges();
    };
    const submit = () => {
      el.querySelector('form')!.dispatchEvent(new Event('submit'));
      fixture.detectChanges();
    };
    return { el, set, submit };
  }

  afterEach(() => http.verify());

  it('saves an expense head with just a name', () => {
    const { el, set, submit } = render();
    set('client-type', 'expense');
    expect(el.querySelector('#client-state')).toBeNull();
    expect(el.querySelector('#client-gstin')).toBeNull();
    expect(el.querySelector('label[for="client-name"]')?.textContent).toContain('Head name');
    set('client-name', 'Salary');
    submit();
    const req = http.expectOne('/api/clients');
    expect(req.request.body).toMatchObject({ partyType: 'expense', name: 'Salary', stateCode: null, gstin: null, phone: null });
    req.flush({ id: 1, name: 'Salary', partyType: 'expense' });
  });

  it('still needs a state for a customer / vendor', () => {
    const { el, set, submit } = render();
    set('client-name', 'Sharma Traders');
    submit();
    http.expectNone('/api/clients');
    expect(el.querySelector('#client-state-error')?.textContent).toContain('Choose a state.');
  });

  it('offers only customers / vendors where heads are not allowed', () => {
    const { el } = render(['party']);
    expect(el.querySelector('#client-type')).toBeNull();
    expect(el.querySelector('#client-state')).not.toBeNull();
  });

  it('lists only the allowed kinds', () => {
    const { el } = render(['party', 'expense']);
    const options = Array.from(el.querySelectorAll<HTMLOptionElement>('#client-type option')).map((o) => o.value);
    expect(options).toEqual(['party', 'expense']);
  });
});
