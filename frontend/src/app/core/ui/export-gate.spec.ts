import { downloadCsv } from './csv';
import { exportAllowed, setExportCheck } from './export-gate';

describe('export gate', () => {
  afterEach(() => setExportCheck(() => true));

  it('allows everything until a check is installed', () => {
    expect(exportAllowed()).toBe(true);
  });

  it('stops CSV downloads when the plan has none', () => {
    const create = vi.spyOn(URL, 'createObjectURL');
    setExportCheck(() => false);
    downloadCsv('x.csv', ['A'], [['1']]);
    expect(create).not.toHaveBeenCalled();
    create.mockRestore();
  });
});
