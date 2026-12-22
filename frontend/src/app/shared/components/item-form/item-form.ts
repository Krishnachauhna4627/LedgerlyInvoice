import { Component, OnInit, inject, input, output, signal } from '@angular/core';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { toApiError } from '../../../core/api/api-error';
import { ItemService } from '../../../core/data/item.service';
import { Item, ItemInput } from '../../../core/data/models';
import { UNITS } from '../../../core/data/units';
import { GST_RATES } from '../../../core/gst/gst-states';
import { ToastService } from '../../../core/ui/toast.service';
import { maxDecimals } from '../../../core/ui/amount-validators';

type Field = 'name' | 'hsnSac' | 'unitPrice' | 'gstRate' | 'openingStock';

const MESSAGES: Record<Field, Record<string, string>> = {
  name: { required: 'Product/service name is required.', maxlength: 'Product/service name is too long.' },
  hsnSac: { pattern: 'HSN/SAC is 4, 6 or 8 digits.' },
  unitPrice: { required: 'Rate is required.', min: "Rate can't be negative.", max: 'Rate is too large.', decimals: 'Rate can have at most 2 decimals.' },
  gstRate: { required: 'GST % is required.', min: "GST % can't be negative.", max: 'GST % must be 100 or less.', decimals: 'GST % can have at most 2 decimals.' },
  openingStock: { min: "Opening stock can't be negative.", max: 'Opening stock is too large.', decimals: 'Opening stock can have at most 3 decimals.' },
};

// Add / edit a saved product or service. Emits the saved item; the parent closes its modal.
@Component({
  selector: 'app-item-form',
  imports: [ReactiveFormsModule],
  templateUrl: './item-form.html',
  styleUrl: './item-form.scss',
})
export class ItemForm implements OnInit {
  private readonly items = inject(ItemService);
  private readonly toast = inject(ToastService);

  readonly item = input<Item | null>(null);
  readonly saved = output<Item>();
  readonly cancelled = output();

  protected rates = GST_RATES;
  protected readonly units = UNITS;
  protected readonly form = inject(NonNullableFormBuilder).group({
    name: ['', [Validators.required, Validators.maxLength(200)]],
    // Same rule as the server: 4, 6 or 8 digits (spaces and dashes are ignored).
    hsnSac: ['', Validators.pattern(/^[\s-]*(\d[\s-]*){4}((\d[\s-]*){2}){0,2}$/)],
    unit: [''],
    // Same limits as the server.
    unitPrice: [0 as number | null, [Validators.required, Validators.min(0), Validators.max(9_999_999_999), maxDecimals(2)]],
    gstRate: [18 as number | null, [Validators.required, Validators.min(0), Validators.max(100), maxDecimals(2)]],
    // Empty means 0.
    openingStock: [null as number | null, [Validators.min(0), Validators.max(999_999_999.999), maxDecimals(3)]],
  });
  protected readonly submitted = signal(false);
  protected readonly submitting = signal(false);
  protected readonly error = signal<string | null>(null);

  ngOnInit(): void {
    const i = this.item();
    if (i) {
      this.form.setValue({
        name: i.name,
        hsnSac: i.hsnSac ?? '',
        unit: i.unit ?? '',
        unitPrice: i.unitPrice,
        gstRate: i.gstRate,
        openingStock: i.openingStock || null,
      });
      // Keep an older rate (e.g. 12 or 28) selectable so editing doesn't silently change it.
      if (!GST_RATES.includes(i.gstRate)) this.rates = [...GST_RATES, i.gstRate].sort((a, b) => a - b);
    }
  }

  protected errorFor(field: Field): string | null {
    const control = this.form.controls[field];
    if (!control.errors || !(control.touched || this.submitted())) return null;
    if (control.errors['server']) return control.errors['server'];
    return MESSAGES[field][Object.keys(control.errors)[0]] ?? 'Please check this field.';
  }

  protected submit(): void {
    this.submitted.set(true);
    if (this.form.invalid || this.submitting()) return;
    const v = this.form.getRawValue();
    const input: ItemInput = {
      name: v.name.trim(),
      hsnSac: v.hsnSac.replace(/[\s-]/g, '') || null,
      unit: v.unit || null,
      unitPrice: Number(v.unitPrice),
      gstRate: Number(v.gstRate),
      openingStock: Number(v.openingStock ?? 0),
    };
    const existing = this.item();
    this.submitting.set(true);
    this.error.set(null);
    (existing ? this.items.update(existing.id, input) : this.items.create(input)).subscribe({
      next: (item) => {
        this.toast.success(existing ? 'Product/service updated' : 'Product/service added');
        this.saved.emit(item);
      },
      error: (err: unknown) => {
        const { message, fieldErrors } = toApiError(err);
        for (const [field, msg] of Object.entries(fieldErrors)) this.form.get(field)?.setErrors({ server: msg });
        this.error.set(message);
        this.submitting.set(false);
      },
    });
  }
}
