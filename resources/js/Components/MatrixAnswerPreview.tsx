import FormattedText from '@/Components/FormattedText';

type Column = { id: string; label: string };
type Row = { id: string; statement: string; correct_column_id?: string; illustration?: { alt?: string } | null };

export default function MatrixAnswerPreview({ columns, rows, imageUrls, numbered = false }: {
    columns: Column[];
    rows: Row[];
    imageUrls?: Record<string, string>;
    numbered?: boolean;
}) {
    const statement = (row: Row, index: number) => <>
        {numbered && <span className="mr-2 font-semibold">{index + 1}.</span>}
        <FormattedText text={row.statement} />
        {imageUrls?.[row.id] && <img src={imageUrls[row.id]} alt={row.illustration?.alt || 'Gambar pernyataan'} className="mt-2 max-h-48 max-w-full rounded-lg object-contain" />}
    </>;

    return <div className="mt-4">
        <ol className="space-y-2 md:hidden">
            {rows.map((row, index) => <li key={row.id} className="rounded-xl border border-slate-200 p-3 text-sm">
                <div className="break-words leading-6 text-slate-800">{statement(row, index)}</div>
                <p className="mt-2 rounded-lg bg-emerald-50 px-3 py-2 font-semibold text-emerald-800">Kunci: {columns.find(column => column.id === row.correct_column_id)?.label || 'Belum ditentukan'}</p>
            </li>)}
        </ol>
        <div className="hidden overflow-x-auto rounded-xl border border-slate-200 md:block">
            <table className="w-full text-sm">
                <thead className="bg-slate-100 text-slate-700"><tr><th scope="col" className="p-3 text-left">Pernyataan</th>{columns.map(column => <th scope="col" key={column.id} className="p-3 text-center">{column.label}</th>)}</tr></thead>
                <tbody>{rows.map((row, index) => <tr key={row.id} className="border-t border-slate-200">
                    <td className="p-3 text-slate-800">{statement(row, index)}</td>
                    {columns.map(column => <td key={column.id} className="p-3 text-center"><span aria-label={row.correct_column_id === column.id ? 'Kunci jawaban' : 'Bukan kunci jawaban'}>{row.correct_column_id === column.id ? '✓' : '○'}</span></td>)}
                </tr>)}</tbody>
            </table>
        </div>
    </div>;
}
