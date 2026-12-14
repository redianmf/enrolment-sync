import { expect, test } from '@playwright/test';

/**
 * The one browser seam: upload -> preview -> filter -> apply -> rejects.
 *
 * The file is generated per run so the create is real on every execution,
 * whatever state the development database is in. Applying it reconciles the
 * database to this file, which is exactly the source-of-truth behaviour the
 * tool promises.
 */
test('uploads, previews, filters, applies and offers the rejects download', async ({
  page,
}) => {
  test.setTimeout(60_000);

  const stamp = String(Date.now());
  const email = `e2e-${stamp}@example.com`;
  const csv = [
    'email,first_name,last_name,course_code,role,status,starts_at,ends_at,source_updated_at',
    `${email},E2e,Tester,CS101,student,active,2026-03-01T09:00:00Z,2026-06-01T17:00:00Z,2026-02-10T08:00:00Z`,
    'bad-email,Bea,Mills,CS901,student,active,2026-03-01T09:00:00Z,2026-06-01T17:00:00Z,2026-02-10T08:00:00Z',
    `${email},E2e,Tester,CS102,student,active,2026-03-01T09:00:00Z,2026-06-01T17:00:00Z,2026-02-10T08:00:00Z`,
    `${email},E2e,Tester,CS102,teacher,active,2026-03-01T09:00:00Z,2026-06-01T17:00:00Z,2026-02-11T08:00:00Z`,
    '',
  ].join('\n');

  await page.goto('/');

  await expect(
    page.getByRole('heading', { name: 'Upload an enrolment export' }),
  ).toBeVisible();

  await page.getByLabel(/choose a csv file/i).setInputFiles({
    name: 'e2e-export.csv',
    mimeType: 'text/csv',
    buffer: Buffer.from(csv, 'utf8'),
  });

  await page.getByRole('button', { name: 'Preview file' }).click();

  await expect(
    page.getByRole('heading', { name: 'Preview: e2e-export.csv' }),
  ).toBeVisible();

  await expect(page.getByRole('listitem', { name: 'Create: 1' })).toBeVisible();
  await expect(
    page.getByRole('listitem', { name: 'Conflict: 2' }),
  ).toBeVisible();
  await expect(page.getByRole('listitem', { name: /Deletions:/ })).toBeVisible();
  await expect(page.getByText(/Available until/)).toBeVisible();

  // The risky counts are visible before Apply is taken.
  await expect(
    page.getByText(/will be created or updated/),
  ).toBeVisible();

  await expect(page.getByText(email).first()).toBeVisible();
  await expect(page.getByText(/not a valid email address/)).toBeVisible();
  await expect(
    page
      .getByText(
        /roles student and teacher disagree|roles teacher and student disagree/,
      )
      .first(),
  ).toBeVisible();

  await page.getByRole('combobox', { name: 'Action', exact: true }).selectOption('conflict');

  await expect(page.getByText('2 matching rows')).toBeVisible();

  await page.getByRole('combobox', { name: 'Action', exact: true }).selectOption('');

  await expect(page.getByText('4 matching rows')).toBeVisible();

  await page.getByRole('searchbox', { name: 'Search' }).fill(email);

  await expect(page.getByText('3 matching rows')).toBeVisible();

  // Clear the search so the table shows the whole file again.
  await page.getByRole('searchbox', { name: 'Search' }).fill('');

  await expect(page.getByText('4 matching rows')).toBeVisible();

  const rejectsLinks = page.getByRole('link', {
    name: /download rejects csv/i,
  });
  await expect(rejectsLinks.first()).toBeVisible();
  await expect(rejectsLinks.first()).toHaveAttribute('href', /\/rejects\.csv$/);

  await page.getByRole('button', { name: 'Apply this file' }).click();

  await expect(
    page.getByRole('heading', { name: 'Apply result' }),
  ).toBeVisible();
  await expect(page.getByText(/1 row written in one transaction/)).toBeVisible();
  await expect(
    page.getByRole('link', { name: /download rejects csv/i }).last(),
  ).toBeVisible();
  await expect(page.getByText(/Still available until/)).toBeVisible();
});
