import { useEffect, useState } from 'react';
import { ApiError } from '../api/client';
import type {
  Action,
  ApplyResponse,
  ImportApi,
  PreviewResponse,
  Reason,
  RowsResponse,
} from '../api/types';
import { formatDateTime, hasChanges, pendingChanges } from '../lib/format';
import { RowsTable } from './RowsTable';
import { SummaryCards } from './SummaryCards';

const ACTIONS: Action[] = [
  'create',
  'update',
  'unchanged',
  'skip',
  'conflict',
];

const REASONS: Reason[] = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
];

const PAGE_SIZE = 50;

interface PreviewPanelProps {
  api: ImportApi;
  session: PreviewResponse;
  onExpired: () => void;
  onReset: () => void;
}

type RowsState =
  | { status: 'loading'; key: string }
  | { status: 'ready'; key: string; data: RowsResponse }
  | { status: 'error'; key: string; message: string };

function messageFor(error: unknown): string {
  return error instanceof Error
    ? error.message
    : 'The preview could not be loaded.';
}

export function PreviewPanel({
  api,
  session,
  onExpired,
  onReset,
}: PreviewPanelProps) {
  const [action, setAction] = useState('');
  const [reason, setReason] = useState('');
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [rows, setRows] = useState<RowsState>({ status: 'loading', key: '' });
  const [applying, setApplying] = useState(false);
  const [applied, setApplied] = useState<ApplyResponse | null>(null);
  const [applyError, setApplyError] = useState<string | null>(null);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setQuery(search.trim());
    }, 250);

    return () => {
      window.clearTimeout(timer);
    };
  }, [search]);

  const rowsKey = `${action}|${reason}|${query}|${String(page)}`;

  useEffect(() => {
    const controller = new AbortController();
    const key = rowsKey;

    api
      .rows(
        session.preview_id,
        {
          action: action === '' ? undefined : action,
          reason: reason === '' ? undefined : reason,
          q: query === '' ? undefined : query,
          page,
          per_page: PAGE_SIZE,
        },
        controller.signal,
      )
      .then((data) => {
        if (!controller.signal.aborted) {
          setRows({ status: 'ready', key, data });
        }
      })
      .catch((problem: unknown) => {
        if (controller.signal.aborted) {
          return;
        }

        if (problem instanceof ApiError && problem.status === 410) {
          onExpired();

          return;
        }

        setRows({ status: 'error', key, message: messageFor(problem) });
      });

    return () => {
      controller.abort();
    };
  }, [api, session.preview_id, action, reason, query, page, rowsKey, onExpired]);

  async function runApply() {
    setApplying(true);
    setApplyError(null);

    try {
      setApplied(await api.apply(session.preview_id));
    } catch (problem) {
      if (problem instanceof ApiError && problem.status === 410) {
        onExpired();

        return;
      }

      setApplyError(messageFor(problem));
    } finally {
      setApplying(false);
    }
  }

  const changes = pendingChanges(session.summary);
  const canApply = hasChanges(session.summary);
  const rejects = api.rejectsUrl(session.preview_id);
  const expiry = formatDateTime(session.expires_at);
  const rowsForCurrentQuery = rows.key === rowsKey ? rows : null;
  const showRowsLoading =
    rowsForCurrentQuery === null || rowsForCurrentQuery.status === 'loading';
  const rowsError =
    rowsForCurrentQuery?.status === 'error' ? rowsForCurrentQuery.message : null;
  const readyRows =
    rowsForCurrentQuery?.status === 'ready' ? rowsForCurrentQuery.data : null;

  return (
    <div className="preview">
      <section aria-labelledby="preview-heading" className="panel">
        <div className="preview-header">
          <div className="section-heading">
            <p className="eyebrow">Step 2</p>
            <h2 id="preview-heading">Preview: {session.filename}</h2>
            <p>
              Nothing has been written. This preview expires at {expiry}.
            </p>
          </div>
          <button className="button button--quiet" onClick={onReset} type="button">
            Start over
          </button>
        </div>

        <SummaryCards summary={session.summary} />

        <div className="apply-bar">
          <div>
            <p className="apply-bar__title">
              {changes === 0
                ? 'No creates or updates to write.'
                : `${String(changes)} enrolment${changes === 1 ? '' : 's'} will be created or updated.`}
            </p>
            <p className="apply-bar__hint">
              {session.summary.deleted > 0
                ? `${String(session.summary.deleted)} stored enrolment${session.summary.deleted === 1 ? '' : 's'} will be deleted.`
                : 'No stored enrolments will be deleted.'}
            </p>
          </div>
          <button
            className="button button--primary"
            disabled={applying || !canApply}
            onClick={() => {
              void runApply();
            }}
            type="button"
          >
            {applying ? 'Applying…' : 'Apply this file'}
          </button>
        </div>

        {applyError !== null ? (
          <p className="error" role="alert">
            {applyError}
          </p>
        ) : null}

        <p className="download">
          <a download href={rejects}>
            Download rejects CSV
          </a>
          <span>Available until {expiry}.</span>
        </p>
      </section>

      {applied !== null ? (
        <section aria-labelledby="result-heading" className="panel result">
          <p className="eyebrow">Step 3</p>
          <h2 id="result-heading">Apply result</h2>
          <p className="result-lead">
            The database now matches this file, except for rows the preview
            skipped or flagged.
          </p>
          <dl className="result-grid">
            <div>
              <dt>Created</dt>
              <dd>{applied.summary.actions.create.toLocaleString()}</dd>
            </div>
            <div>
              <dt>Updated</dt>
              <dd>{applied.summary.actions.update.toLocaleString()}</dd>
            </div>
            <div>
              <dt>Deleted</dt>
              <dd>{applied.summary.deleted.toLocaleString()}</dd>
            </div>
            <div>
              <dt>Rejected</dt>
              <dd>{applied.summary.rejected.toLocaleString()}</dd>
            </div>
            <div>
              <dt>Unchanged</dt>
              <dd>{applied.summary.actions.unchanged.toLocaleString()}</dd>
            </div>
            <div>
              <dt>Conflicts</dt>
              <dd>{applied.summary.actions.conflict.toLocaleString()}</dd>
            </div>
          </dl>
          <p className="result-written">
            {`${applied.written.toLocaleString()} ${applied.written === 1 ? 'row' : 'rows'} written in one transaction.`}
          </p>
          <p className="download">
            <a download href={rejects}>
              Download rejects CSV
            </a>
            <span>Still available until {expiry}.</span>
          </p>
          <button className="button" onClick={onReset} type="button">
            Upload another file
          </button>
        </section>
      ) : null}

      <section aria-labelledby="rows-heading" className="panel">
        <div className="section-heading">
          <h2 id="rows-heading">Every classified row</h2>
          <p>Filter by action, by reason, or search an email or course code.</p>
        </div>

        <div className="filters">
          <label>
            <span>Action</span>
            <select
              onChange={(event) => {
                setAction(event.target.value);
                setPage(1);
              }}
              value={action}
            >
              <option value="">All actions</option>
              {ACTIONS.map((value) => (
                <option key={value} value={value}>
                  {value}
                </option>
              ))}
            </select>
          </label>

          <label>
            <span>Reason</span>
            <select
              onChange={(event) => {
                setReason(event.target.value);
                setPage(1);
              }}
              value={reason}
            >
              <option value="">All reasons</option>
              {REASONS.map((value) => (
                <option key={value} value={value}>
                  {value}
                </option>
              ))}
            </select>
          </label>

          <label className="filters__search">
            <span>Search</span>
            <input
              onChange={(event) => {
                setSearch(event.target.value);
                setPage(1);
              }}
              placeholder="email or course code"
              type="search"
              value={search}
            />
          </label>
        </div>

        {showRowsLoading ? (
          <p className="loading" role="status">
            Loading rows…
          </p>
        ) : null}

        {rowsError !== null ? (
          <p className="error" role="alert">
            {rowsError}
          </p>
        ) : null}

        {readyRows !== null ? (
          <>
            <RowsTable rows={readyRows.rows} />
            <div className="pagination">
              <button
                className="button button--quiet"
                disabled={readyRows.page <= 1}
                onClick={() => {
                  setPage((current) => Math.max(1, current - 1));
                }}
                type="button"
              >
                Previous
              </button>
              <span>
                Page {readyRows.page} of {Math.max(1, readyRows.total_pages)} ·{' '}
                {readyRows.total.toLocaleString()} matching rows
              </span>
              <button
                className="button button--quiet"
                disabled={readyRows.page >= readyRows.total_pages}
                onClick={() => {
                  setPage((current) => current + 1);
                }}
                type="button"
              >
                Next
              </button>
            </div>
          </>
        ) : null}
      </section>
    </div>
  );
}
