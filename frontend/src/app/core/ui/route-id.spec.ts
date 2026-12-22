import { parseRouteId } from './route-id';

describe('parseRouteId', () => {
  it('reads positive whole numbers', () => {
    expect(parseRouteId('42')).toBe(42);
  });

  it('refuses anything else', () => {
    for (const bad of [null, '', 'abc', '0', '-2', '1.5', '1e3', ' 7', '00012345678901234567']) {
      expect(parseRouteId(bad)).toBeNull();
    }
  });
});
