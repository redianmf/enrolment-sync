import { describe, expect, it } from 'vitest';
import type { PreviewRow } from '../api/types';
import {
  formatDateTime,
  hasChanges,
  pendingChanges,
  reasonExplanation,
  rowExplanation,
} from './format';

function row(overrides: Partial<PreviewRow> = {}): PreviewRow {
  return {
    line: 1,
    action: 'create',
    reason: 'ok',
    detail: 'new enrolment',
    warning: null,
    email: 'ada@example.com',
    course_code: 'CS101',
    values: {},
    ...overrides,
  };
}

describe('formatting the classification', () => {
  it('explains each action without leaning on the reason code', () => {
    expect(rowExplanation(row({ action: 'create' }))).toMatch(
      /New enrolment/,
    );
    expect(rowExplanation(row({ action: 'update' }))).toMatch(
      /replaces the stored enrolment/i,
    );
    expect(rowExplanation(row({ action: 'unchanged' }))).toMatch(
      /Already matches/,
    );
  });

  it('explains every reason in plain language', () => {
    expect(reasonExplanation('invalid_email')).toMatch(/not valid/);
    expect(reasonExplanation('missing_field')).toMatch(/blank or holds/);
    expect(reasonExplanation('bad_date')).toMatch(/could not be read/);
    expect(reasonExplanation('ends_before_start')).toMatch(/before the start/);
    expect(reasonExplanation('role_conflict_in_file')).toMatch(/more than one role/);
    expect(reasonExplanation('stale_source')).toMatch(/Stored data is newer/);
    expect(reasonExplanation('duplicate_in_file')).toMatch(/earlier row/);
  });

  it('counts only writes and deletions as changes', () => {
    const summary = {
      rows: 4,
      actions: {
        create: 2,
        update: 1,
        unchanged: 9,
        skip: 1,
        conflict: 1,
      },
      rejected: 1,
      warnings: 0,
      deleted: 0,
    };

    expect(pendingChanges(summary)).toBe(3);
    expect(hasChanges(summary)).toBe(true);
    expect(hasChanges({ ...summary, actions: { ...summary.actions, create: 0, update: 0 } })).toBe(false);
    expect(
      hasChanges({
        ...summary,
        actions: { ...summary.actions, create: 0, update: 0 },
        deleted: 2,
      }),
    ).toBe(true);
  });

  it('formats UTC timestamps in the viewer timezone and tolerates bad input', () => {
    expect(formatDateTime('2026-12-14T12:30:00Z')).not.toBe(
      '2026-12-14T12:30:00Z',
    );
    expect(formatDateTime('not a date')).toBe('not a date');
  });
});
