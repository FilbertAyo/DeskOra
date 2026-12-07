<!DOCTYPE html>
<html>

<head>
    <style>
        @page {
            size: A4 portrait;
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
    <h4>RUNNING BALANCE REPORT</h4>
    @if(!empty($department))
        <h4>{{ $department }}</h4>
    @endif

    <table>
        <thead>
            <tr>
                <th>{{ $filterType ? 'Date' : 'Transaction Date' }}</th>
                @unless ($isFiltered)
                    <th>Name</th>
                    <th>Deposit</th>
                @endunless
                <th>Deduction</th>
                <th>Running Balance</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($transactions as $tx)
                <tr>
                    <td>{{ $tx['label'] ?? \Carbon\Carbon::parse($tx['date'])->format('Y-m-d') }}</td>
                    @unless ($isFiltered)
                        <td>{{ $tx['requested_by'] ?? '-' }}</td>
                        <td>{{ $tx['deposit'] ? number_format($tx['deposit']) : '-' }}</td>
                    @endunless
                    <td>{{ $tx['deduction'] ? number_format($tx['deduction']) : '-' }}</td>
                    <td>{{ number_format($tx['remaining']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

</body>

</html>
