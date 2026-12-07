import { jsPDF } from 'jspdf';
import { autoTable } from 'jspdf-autotable';

export type AttendanceSchool = { name: string; npsn: string | null };
export type AttendanceGroup = {
    id: string;
    date: string;
    dateLabel: string;
    sessionNumber: number;
    timeLabel: string;
    subject: string;
    packages: string[];
    students: { name: string; nisn: string | null }[];
};

const clean = (value: string) => value.replace(/[\u2010-\u2015]/g, '-').replace(/\u00a0/g, ' ');

export function createAttendancePdf(school: AttendanceSchool, groups: AttendanceGroup[], sample = false): jsPDF {
    const printable = groups.filter((group) => group.students.length > 0);
    if (printable.length === 0) throw new Error('Belum ada peserta selesai untuk dicetak.');
    const doc = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4', compress: true });
    doc.setProperties({ title: 'Daftar Hadir Try Out - TOA', author: 'TOA - Try Out Adaptif' });
    const margin = 12;
    const width = doc.internal.pageSize.getWidth() - margin * 2;
    for (const [index, group] of printable.entries()) {
        if (index > 0) doc.addPage();
        const firstPage = doc.getNumberOfPages();
        const [year, month, day] = group.date.split('-');
        const rowDate = `${group.dateLabel.split(',')[0]}, ${day}/${month}/${year}`;
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(9);
        const schoolLines: string[] = doc.splitTextToSize(clean(school.name), width);
        const packageLines: string[] = doc.splitTextToSize(clean(`Paket: ${group.packages.join(', ')}`), width);
        const subjectLines: string[] = doc.splitTextToSize(clean(`Mata pelajaran: ${group.subject}`), width);
        const schoolY = 28;
        const npsnY = schoolY + schoolLines.length * 4.2;
        const dateY = npsnY + 6;
        const subjectY = dateY + 5;
        const packageY = subjectY + subjectLines.length * 4.2 + 1;
        const tableY = packageY + packageLines.length * 4.2 + 4;
        const drawHeader = () => {
            doc.setTextColor('#111827');
            doc.setFont('helvetica', 'bold'); doc.setFontSize(8);
            doc.text('TOA | TRY OUT ADAPTIF', margin, 12);
            if (sample) {
                doc.setTextColor('#92400e');
                doc.text('CONTOH - DATA FIKTIF', 210 - margin, 12, { align: 'right' });
                doc.setTextColor('#111827');
            }
            doc.setFontSize(14); doc.text('DAFTAR HADIR PESERTA', margin, 21);
            doc.setFont('helvetica', 'normal'); doc.setFontSize(9);
            doc.text(schoolLines, margin, schoolY);
            doc.text(`NPSN: ${school.npsn || '-'}`, margin, npsnY);
            doc.text(clean(`${group.dateLabel} | Sesi ${group.sessionNumber} | ${group.timeLabel}`), margin, dateY);
            doc.text(subjectLines, margin, subjectY);
            doc.text(packageLines, margin, packageY);
        };
        autoTable(doc, {
            startY: tableY,
            margin: { top: tableY, left: margin, right: margin, bottom: 17 },
            theme: 'grid', showHead: 'everyPage', rowPageBreak: 'avoid',
            head: [['No.', 'Nama lengkap', 'NISN', 'Hari/tanggal', 'Mata pelajaran', 'TTD', 'Keterangan']],
            body: group.students.map((student, number) => [String(number + 1), clean(student.name), student.nisn || '-', clean(rowDate), clean(group.subject), '', '']),
            styles: { font: 'helvetica', fontSize: 8, cellPadding: 1.6, minCellHeight: 11, valign: 'middle', textColor: '#111827', lineColor: '#6b7280', lineWidth: 0.15, overflow: 'visible' },
            headStyles: { fillColor: '#f1f5f9', textColor: '#111827', fontStyle: 'bold', fontSize: 7.5, halign: 'center' },
            columnStyles: { 0: { cellWidth: 7, halign: 'center' }, 1: { cellWidth: 58 }, 2: { cellWidth: 23, halign: 'center' }, 3: { cellWidth: 32 }, 4: { cellWidth: 25 }, 5: { cellWidth: 20 }, 6: { cellWidth: width - 165 } },
            didParseCell: ({ cell }) => {
                // Fit complete text to one line without cutting names or identifiers.
                const value = cell.text.join(' ').replace(/\s+/g, ' ').trim();
                cell.text = [value];
                doc.setFont(cell.styles.font, cell.styles.fontStyle);
                doc.setFontSize(cell.styles.fontSize);
                const available = Number(cell.styles.cellWidth) - cell.padding('horizontal');
                const textWidth = doc.getTextWidth(value);
                if (textWidth > available * 0.96 && available > 0) {
                    cell.styles.fontSize *= available / textWidth * 0.96;
                }
            },
            willDrawPage: drawHeader,
        });
        const lastPage = doc.getNumberOfPages();
        for (let page = firstPage; page <= lastPage; page++) {
            doc.setPage(page);
            doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor('#475569');
            doc.text('Peserta yang sudah selesai mengerjakan. TTD dan keterangan diisi manual.', margin, 285);
            doc.text(`Sesi ${group.sessionNumber} | Halaman ${page - firstPage + 1}/${lastPage - firstPage + 1}`, 210 - margin, 291, { align: 'right' });
        }
    }
    return doc;
}
