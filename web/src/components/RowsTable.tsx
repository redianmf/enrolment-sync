import type { PreviewRow } from '../api/types';
import { actionLabels, rowExplanation } from '../lib/format';

interface RowsTableProps {
  rows: PreviewRow[];
}

export function RowsTable({ rows }: RowsTableProps) {
  if (rows.length === 0) {
    return <p className="empty">No rows match these filters.</p>;
  }

  return (
    <div className="table-wrap">
      <table>
        <caption className="visually-hidden">Classified enrolment rows</caption>
        <thead>
          <tr>
            <th scope="col">Line</th>
            <th scope="col">Action</th>
            <th scope="col">Person</th>
            <th scope="col">Course</th>
            <th scope="col">Why</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.line}>
              <td className="numeric">{row.line}</td>
              <td>
                <span className={`badge badge--${row.action}`}>
                  {actionLabels[row.action]}
                </span>
              </td>
              <td>
                <span className="person">{row.email}</span>
                {row.warning !== null ? (
                  <span className="warning">{row.warning}</span>
                ) : null}
              </td>
              <td>{row.course_code === '' ? '—' : row.course_code}</td>
              <td>
                <span>{rowExplanation(row)}</span>
                {row.detail !== '' ? (
                  <span className="detail">{row.detail}</span>
                ) : null}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
