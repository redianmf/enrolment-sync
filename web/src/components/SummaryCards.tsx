import type { PreviewSummary } from '../api/types';

interface SummaryCardsProps {
  summary: PreviewSummary;
}

const cards: Array<{
  key: keyof PreviewSummary['actions'];
  label: string;
  tone: string;
}> = [
  { key: 'create', label: 'Create', tone: 'create' },
  { key: 'update', label: 'Update', tone: 'update' },
  { key: 'unchanged', label: 'Unchanged', tone: 'unchanged' },
  { key: 'skip', label: 'Skip', tone: 'skip' },
  { key: 'conflict', label: 'Conflict', tone: 'conflict' },
];

export function SummaryCards({ summary }: SummaryCardsProps) {
  return (
    <section aria-labelledby="summary-heading" className="summary">
      <div className="section-heading">
        <h2 id="summary-heading">What this file would change</h2>
        <p>
          {summary.rows.toLocaleString()} rows read. Rejected rows are counted
          inside Skip.
        </p>
      </div>

      <ul className="summary-grid">
        {cards.map((card) => (
          <li
            aria-label={`${card.label}: ${String(summary.actions[card.key])}`}
            className={`summary-card summary-card--${card.tone}`}
            key={card.key}
          >
            <span className="summary-card__label">{card.label}</span>
            <strong className="summary-card__value">
              {summary.actions[card.key].toLocaleString()}
            </strong>
          </li>
        ))}

        <li
          aria-label={`Deletions: ${String(summary.deleted)}`}
          className="summary-card summary-card--deleted"
        >
          <span className="summary-card__label">Deletions</span>
          <strong className="summary-card__value">
            {summary.deleted.toLocaleString()}
          </strong>
          <span className="summary-card__note">
            stored enrolments not named in the file
          </span>
        </li>
      </ul>

      <p className="summary-footnote">
        {summary.rejected.toLocaleString()} rejected
        {summary.warnings > 0
          ? ` · ${summary.warnings.toLocaleString()} accepted with a warning`
          : ''}
      </p>

      {summary.deleted > 0 ? (
        <p className="deletion-warning" role="note">
          Apply will remove {summary.deleted.toLocaleString()} stored
          enrolment{summary.deleted === 1 ? '' : 's'} that the file does not
          name.
        </p>
      ) : null}
    </section>
  );
}
