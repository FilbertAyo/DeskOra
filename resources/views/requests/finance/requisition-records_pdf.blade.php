<!DOCTYPE html>
<html>

<head>
    <style>
        @page {
            size: A4 landscape;
            margin: 18mm 10mm 10mm 10mm;
        }

        body {
            font-family: Arial, sans-serif;
            font-size: 9pt;
            margin: 0;
        }

        .page-logo {
            position: fixed;
            top: -12mm;
            left: 0;
            right: 0;
            height: 12mm;
            text-align: center;
        }

        .page-logo img {
            max-height: 32px;
            max-width: 120px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
            font-size: 9pt;
        }

        th,
        td {
            border: 1px solid #000;
            padding: 5px;
            text-align: left;
            font-size: 9pt;
            vertical-align: top;
            word-wrap: break-word;
        }

        h2,
        h4 {
            text-align: center;
            margin: 0;
            font-size: 9pt;
        }

        h2 {
            font-size: 11pt;
            margin-bottom: 2px;
        }
    </style>
</head>

<body>
    @if(!empty($logoAbsolutePath) && is_file($logoAbsolutePath))
        <div class="page-logo">
            <img src="{{ $logoAbsolutePath }}" alt="Logo">
        </div>
    @endif

    <h2>{{ $organizationName ?? 'ADILISHA' }}</h2>
    <h4>REQUISITION RECORDS REPORT</h4>
    @if(!empty($department))
        <h4>{{ $department }}</h4>
    @endif

    <table>
        <thead>
            <tr>
                @if ($isFiltered)
                    <th>Period</th>
                    <th>Requisitions</th>
                    <th>Amount</th>
                    <th>Cumulative Total</th>
                @else
                    <th>Date Authorized</th>
                    <th>Reference</th>
                    <th>Requester</th>
                    <th>Activity</th>
                    <th>Project</th>
                    <th>Budget Code</th>
                    <th>Amount</th>
                    <th>Cumulative Total</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($transactions as $tx)
                <tr>
                    @if ($isFiltered)
                        <td>{{ $tx['label'] }}</td>
                        <td>{{ $tx['count'] }}</td>
                        <td>{{ number_format($tx['amount'], 2) }}</td>
                        <td>{{ number_format($tx['cumulative'], 2) }}</td>
                    @else
                        <td>{{ \Carbon\Carbon::parse($tx['date'])->format('Y-m-d') }}</td>
                        <td>{{ $tx['reference'] }}</td>
                        <td>{{ $tx['requester'] }}</td>
                        <td>{{ $tx['activity'] }}</td>
                        <td>{{ $tx['project'] }}</td>
                        <td>{{ $tx['budget_code'] }}</td>
                        <td>{{ number_format($tx['amount'], 2) }}</td>
                        <td>{{ number_format($tx['cumulative'], 2) }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

</body>

</html>
