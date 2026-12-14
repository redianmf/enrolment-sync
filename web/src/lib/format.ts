import type { Action, PreviewRow, PreviewSummary } from '../api/types';

export const actionLabels: Record<Action, string> = {
  create: 'Create',
  update: 'Update',
  unchanged: 'Unchanged',
  skip: 'Skip',
  conflict: 'Conflict',
};

export function formatDateTime(iso: string): string {
  const date = new Date(iso);

  if (Number.isNaN(date.getTime())) {
    return iso;
  }

  return new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(date);
}

export function pendingChanges(summary: PreviewSummary): number {
  return summary.actions.create + summary.actions.update;
}

export function hasChanges(summary: PreviewSummary): boolean {
  return pendingChanges(summary) > 0 || summary.deleted > 0;
}

export function plural(count: number, singular: string): string {
  return `${String(count)} ${singular}${count === 1 ? '' : 's'}`;
}

export function rowExplanation(row: PreviewRow): string {
  if (row.reason !== 'ok') {
    return reasonExplanation(row.reason);
  }

  switch (row.action) {
    case 'create':
      return 'New enrolment: the file names a person and course that are not stored yet.';
    case 'update':
      return 'The file is newer, so applying replaces the stored enrolment.';
    case 'unchanged':
      return 'Already matches the stored enrolment; applying issues no write.';
    case 'skip':
      return 'This row is skipped; its detail explains why.';
    case 'conflict':
      return 'The file contradicts itself, so nothing is written for this row.';
  }
}

export function reasonExplanation(reason: PreviewRow['reason']): string {
  switch (reason) {
    case 'ok':
      return 'No validation problem.';
    case 'invalid_email':
      return 'The email address is not valid. The row is not imported.';
    case 'missing_field':
      return 'A required field is blank or holds an unknown value. The row is not imported.';
    case 'bad_date':
      return 'A timestamp could not be read. The row is not imported.';
    case 'ends_before_start':
      return 'The end date is before the start date. The row is not imported.';
    case 'role_conflict_in_file':
      return 'The file gives the same person and course more than one role, so neither row is applied.';
    case 'stale_source':
      return 'Stored data is newer than this row, or an earlier row in the file already covers it. The store is left untouched.';
    case 'duplicate_in_file':
      return 'An earlier row in the file already covers this person, course and role. This repeat is ignored.';
  }
}
