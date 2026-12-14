import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { SummaryCards } from './SummaryCards';

describe('SummaryCards', () => {
  it('shows every action, rejected rows and the deletion count', () => {
    render(
      <SummaryCards
        summary={{
          rows: 12,
          actions: {
            create: 2,
            update: 1,
            unchanged: 3,
            skip: 4,
            conflict: 2,
          },
          rejected: 2,
          warnings: 1,
          deleted: 5,
        }}
      />,
    );

    expect(screen.getByRole('listitem', { name: 'Create: 2' })).toBeVisible();
    expect(screen.getByRole('listitem', { name: 'Update: 1' })).toBeVisible();
    expect(
      screen.getByRole('listitem', { name: 'Unchanged: 3' }),
    ).toBeVisible();
    expect(screen.getByRole('listitem', { name: 'Skip: 4' })).toBeVisible();
    expect(
      screen.getByRole('listitem', { name: 'Conflict: 2' }),
    ).toBeVisible();
    expect(screen.getByRole('listitem', { name: 'Deletions: 5' })).toBeVisible();
    expect(screen.getByText(/2 rejected/)).toBeVisible();
    expect(screen.getByText(/1 accepted with a warning/)).toBeVisible();
    expect(
      screen.getByText(/Apply will remove 5 stored enrolments/),
    ).toBeVisible();
  });

  it('does not warn about deletion when nothing would be removed', () => {
    render(
      <SummaryCards
        summary={{
          rows: 1,
          actions: {
            create: 1,
            update: 0,
            unchanged: 0,
            skip: 0,
            conflict: 0,
          },
          rejected: 0,
          warnings: 0,
          deleted: 0,
        }}
      />,
    );

    expect(
      screen.queryByText(/Apply will remove/),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByText(/accepted with a warning/),
    ).not.toBeInTheDocument();
  });
});
