import { describe, expect, it } from 'vitest';
import { planInterval, planPrice } from './plan-price';

describe('planPrice', () => {
  it('formats rupees and dirhams with the billing interval', () => {
    expect(planPrice('4990.00', 'INR', 12)).toBe('₹4,990 / year');
    expect(planPrice(25, 'AED', 1)).toContain('/ month');
    expect(planPrice(25, 'AED', 1)).toContain('25');
  });

  it('names longer intervals', () => {
    expect(planInterval(6)).toBe('6 months');
    expect(planInterval(24)).toBe('2 years');
  });
});
