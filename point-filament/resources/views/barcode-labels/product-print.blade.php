<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Product Barcode - {{ $product->name }}</title>
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            padding: 20px;
            font-family: Arial, sans-serif;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            background: #f5f5f5;
        }
        .label {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            text-align: center;
            max-width: 300px;
        }
        .product-name {
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 15px;
            color: #333;
        }
        .barcode {
            margin: 15px 0;
        }
        .barcode svg {
            max-width: 100%;
            height: auto;
        }
        .barcode-code {
            font-size: 14px;
            font-family: monospace;
            color: #666;
            margin-top: 10px;
        }
        @media print {
            body {
                background: white;
                padding: 0;
            }
            .label {
                box-shadow: none;
                border: 1px solid #ddd;
            }
        }
    </style>
</head>
<body>
    <div class="label">
        <div class="product-name">{{ $product->name }}</div>
        <div class="barcode">
            {!! $barcodeSvg !!}
        </div>
        <div class="barcode-code">{{ $value }}</div>
    </div>
    <script>
        window.print();
    </script>
</body>
</html>