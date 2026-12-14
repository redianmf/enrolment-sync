import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { ApiError } from './api/client';
import type {
  ApplyResponse,
  ImportApi,
  PreviewResponse,
  RowsResponse,
  UploadOptions,
} from './api/types';
import { App } from './App';

const preview: PreviewResponse = {
  preview_id: 'a'.repeat(32),
  filename: 'export.csv',
  summary: {
    rows: 5,
    actions: {
      create: 2,
      update: 1,
      unchanged: 0,
      skip: 1,
      conflict: 1,
    },
    rejected: 1,
    warnings: 1,
    deleted: 3,
  },
  expires_at: '2026-12-14T12:30:00Z',
};

const rows: RowsResponse = {
  preview_id: preview.preview_id,
  page: 1,
  per_page: 50,
  total: 3,
  total_pages: 1,
  rows: [
    {
      line: 1,
      action: 'create',
      reason: 'ok',
      detail: 'new enrolment',
      warning: null,
      email: 'ada@example.com',
      course_code: 'CS101',
      values: {},
    },
    {
      line: 2,
      action: 'skip',
      reason: 'stale_source',
      detail:
        'source_updated_at 2026-02-10T08:00:00Z is older than stored 2026-03-01T08:00:00Z',
      warning: null,
      email: 'grace@example.com',
      course_code: 'CS102',
      values: {},
    },
    {
      line: 3,
      action: 'conflict',
      reason: 'role_conflict_in_file',
      detail: 'roles teacher and student disagree for this person and course',
      warning: null,
      email: 'linus@example.com',
      course_code: 'CS103',
      values: {},
    },
  ],
};

const applied: ApplyResponse = {
  preview_id: preview.preview_id,
  summary: {
    ...preview.summary,
    actions: {
      create: 2,
      update: 1,
      unchanged: 0,
      skip: 1,
      conflict: 1,
    },
  },
  written: 3,
};

function fakeApi(overrides: Partial<ImportApi> = {}): ImportApi {
  return {
    createPreview: vi.fn(
      (_file: File, options?: UploadOptions): Promise<PreviewResponse> => {
        options?.onProgress?.(100);

        return Promise.resolve(preview);
      },
    ),
    rows: vi.fn((): Promise<RowsResponse> => Promise.resolve(rows)),
    apply: vi.fn((): Promise<ApplyResponse> => Promise.resolve(applied)),
    rejectsUrl: (id: string) => `/api/previews/${id}/rejects.csv`,
    ...overrides,
  };
}

function csvFile(): File {
  return new File(
    ['email,first_name,last_name\nada@example.com,Ada,Lovelace\n'],
    'export.csv',
    { type: 'text/csv' },
  );
}

async function uploadAndSubmit(api: ImportApi): Promise<void> {
  const user = userEvent.setup();
  render(<App api={api} />);
  await user.upload(screen.getByLabelText(/choose a csv file/i), csvFile());
  await user.click(screen.getByRole('button', { name: 'Preview file' }));
}

describe('App', () => {
  it('takes a file from upload to preview, filters, apply and rejects', async () => {
    const rowsMock = vi.fn(
      (): Promise<RowsResponse> => Promise.resolve(rows),
    );
    const api = fakeApi({ rows: rowsMock });
    const user = userEvent.setup();

    render(<App api={api} />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), csvFile());
    expect(screen.getByText('export.csv')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Preview file' }));

    expect(
      await screen.findByRole('heading', { name: 'Preview: export.csv' }),
    ).toBeInTheDocument();
    expect(screen.getByRole('listitem', { name: 'Create: 2' })).toBeVisible();
    expect(
      screen.getByRole('listitem', { name: 'Deletions: 3' }),
    ).toBeVisible();
    expect(
      screen.getByText(/Apply will remove 3 stored enrolments/),
    ).toBeVisible();

    expect(
      await screen.findByText(
        /source_updated_at 2026-02-10T08:00:00Z is older than stored/,
      ),
    ).toBeVisible();
    expect(
      screen.getByText(/roles teacher and student disagree/),
    ).toBeVisible();
    expect(
      screen.getByText(/Stored data is newer than this row/),
    ).toBeVisible();

    await user.selectOptions(screen.getByLabelText('Action'), 'conflict');

    expect(rowsMock).toHaveBeenLastCalledWith(
      preview.preview_id,
      expect.objectContaining({ action: 'conflict', page: 1 }),
      expect.anything(),
    );

    await user.click(screen.getByRole('button', { name: 'Apply this file' }));

    expect(
      await screen.findByRole('heading', { name: 'Apply result' }),
    ).toBeVisible();

    const result = screen
      .getByRole('heading', { name: 'Apply result' })
      .closest('section');
    expect(result).not.toBeNull();

    if (result !== null) {
      expect(within(result).getByText('Created')).toBeVisible();
      expect(within(result).getByText('Deleted')).toBeVisible();
      expect(within(result).getByText(/3 rows written/)).toBeVisible();
    }

    const links = screen.getAllByRole('link', {
      name: /download rejects csv/i,
    });
    expect(links[0]).toHaveAttribute(
      'href',
      `/api/previews/${preview.preview_id}/rejects.csv`,
    );
    expect(screen.getAllByText(/Available until/).length).toBeGreaterThan(0);
  });

  it('reports a file-level rejection in place', async () => {
    const api = fakeApi({
      createPreview: vi.fn(
        (): Promise<PreviewResponse> =>
          Promise.reject(
            new ApiError(
              422,
              'invalid_csv',
              'The file is missing required column(s): email.',
            ),
          ),
      ),
    });
    const user = userEvent.setup();

    render(<App api={api} />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), csvFile());
    await user.click(screen.getByRole('button', { name: 'Preview file' }));

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'The file is missing required column(s): email.',
    );
    expect(
      screen.getByRole('heading', { name: 'Upload an enrolment export' }),
    ).toBeVisible();
  });

  it('returns to upload with an explanation when the preview is gone', async () => {
    const api = fakeApi({
      rows: vi.fn(
        (): Promise<RowsResponse> =>
          Promise.reject(
            new ApiError(410, 'preview_gone', 'This preview has expired.'),
          ),
      ),
    });

    await uploadAndSubmit(api);

    expect(
      await screen.findByText(/That preview expired or was removed/),
    ).toBeVisible();
    expect(
      screen.getByRole('heading', { name: 'Upload an enrolment export' }),
    ).toBeVisible();
  });

  it('refuses a file that is not a CSV before contacting the server', async () => {
    const createPreviewMock = vi.fn(
      (): Promise<PreviewResponse> => Promise.resolve(preview),
    );
    const api = fakeApi({ createPreview: createPreviewMock });
    const user = userEvent.setup({ applyAccept: false });

    render(<App api={api} />);
    await user.upload(
      screen.getByLabelText(/choose a csv file/i),
      new File(['notes'], 'notes.txt', { type: 'text/plain' }),
    );

    expect(screen.getByRole('alert')).toHaveTextContent(
      'Choose a .csv file exported from the student system.',
    );
    expect(createPreviewMock).not.toHaveBeenCalled();
  });
});
