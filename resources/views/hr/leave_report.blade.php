<!DOCTYPE html>
<html>
<head>
    <title>Leave Credit Certification</title>
    <style>
        body {
            font-family: Arial, sans-serif;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
        }
        th, td {
            border: 1px solid black;
            padding: 8px;
            text-align: center;
        }
        .signature {
            margin-top: 20px;
            text-align: center;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <h3>A CERTIFICATION OF LEAVE CREDITS</h3>
    <p>As of {{ $date }}</p>

    <table>
        <tr>
            <th></th>
            <th>Vacation Leave</th>
            <th>Sick Leave</th>
        </tr>
        <tr>
            <td>Total Earned</td>
            <td>{{ $vacationBefore }}</td>
            <td>{{ $sickBefore }}</td>
        </tr>
        <tr>
            <td>Less this application</td>
            <td>{{ $vacationDeduction }}</td>
            <td>{{ $sickDeduction }}</td>
        </tr>
        <tr>
            <td>Balance</td>
            <td>{{ $vacationBalance }}</td>
            <td>{{ $sickBalance }}</td>
        </tr>
    </table>

    <div class="signature">
        <p>_________________________</p>
        <p>{{ \App\Models\HRSupervisor::query()->first()?->hr_name ?? 'HR Officer' }}</p>
        <p>HRMO</p>
    </div>
</body>
</html>
