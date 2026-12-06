<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm;
        }

        body {
            font-family: 'Times New Roman', Times-Roman, Times, serif;
            font-size: 10pt;
            color: #000;
            margin: 0;
            text-align: justify;
        }

        h1 {
            margin: 0 0 4px 0;
            text-align: center;
            font-size: 16pt;
            font-weight: bold;
        }

        .doc-subtitle {
            margin: 0 0 16px 0;
            text-align: center;
            font-size: 11pt;
        }

        .meta {
            margin-bottom: 18px;
            font-size: 10pt;
        }

        .meta table {
            width: 100%;
            border-collapse: collapse;
        }

        .meta td {
            padding: 3px 0;
            vertical-align: top;
        }

        .meta .label {
            width: 28%;
            font-weight: bold;
        }

        .week-title {
            margin-top: 16px;
            margin-bottom: 6px;
            font-size: 11pt;
            font-weight: bold;
        }

        table.achievements {
            width: 100%;
            border-collapse: collapse;
            font-size: 9pt;
            table-layout: fixed;
            margin-bottom: 8px;
        }

        table.achievements th,
        table.achievements td {
            border: 1px solid #000;
            padding: 5px;
            text-align: left;
            vertical-align: top;
            word-wrap: break-word;
            word-break: break-word;
            overflow-wrap: anywhere;
        }

        table.achievements th {
            background: #f5f5f5;
        }

        table.achievements td.num {
            width: 8%;
            text-align: center;
        }

        .empty {
            margin-top: 24px;
            text-align: center;
            font-style: italic;
        }

        .footer-note {
            margin-top: 24px;
            font-size: 8pt;
            color: #444;
        }
    </style>
</head>
<body>
    <h1>Annual Achievement Report</h1>
    <p class="doc-subtitle">{{ $year }}</p>

    <div class="meta">
        <table>
            <tr>
                <td class="label">Staff member</td>
                <td>{{ $user->name }}</td>
            </tr>
            @if(!empty($user->title))
                <tr>
                    <td class="label">Title</td>
                    <td>{{ $user->title }}</td>
                </tr>
            @endif
            @if(!empty($departmentName))
                <tr>
                    <td class="label">Department</td>
                    <td>{{ $departmentName }}</td>
                </tr>
            @endif
            <tr>
                <td class="label">Report year</td>
                <td>{{ $year }}</td>
            </tr>
            <tr>
                <td class="label">Generated</td>
                <td>{{ $generatedAt->format('d M Y, H:i') }}</td>
            </tr>
        </table>
    </div>

    <p>
        This document consolidates key achievements submitted through weekly staff reports during {{ $year }}.
        Achievement descriptions are shown as originally recorded.
    </p>

    @if($weeks->isEmpty())
        <p class="empty">No submitted weekly achievements were found for {{ $year }}.</p>
    @else
        @foreach($weeks as $week)
            <div class="week-title">
                Week {{ $week['week_number'] }}
                @if(!empty($week['date_range']))
                    · {{ $week['date_range'] }}
                @endif
            </div>
            <table class="achievements">
                <thead>
                    <tr>
                        <th class="num">No.</th>
                        <th>Achievement</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($week['achievements'] as $index => $achievement)
                        <tr>
                            <td class="num">{{ $index + 1 }}</td>
                            <td>{{ $achievement }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endforeach
    @endif

    <p class="footer-note">
        Source: DeskOra weekly reports · Original achievement text preserved · Chronological by reporting week.
    </p>
</body>
</html>
