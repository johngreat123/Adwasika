// Power BI / Excel Power Query feed file (.pq). The query calls the read-only report API
// with an "analytics" API key and returns one table per report: money converted from
// pesewas to cedis, columns typed and named with their on-screen labels.

export const FEED_REPORTS = [
  ['Sales summary', 'sales_summary'],
  ['Sales by branch', 'sales_by_branch'],
  ['Sales by cashier', 'sales_by_cashier'],
  ['Sales by product', 'sales_by_product'],
  ['Sales by category', 'sales_by_category'],
  ['Sales by payment method', 'sales_by_payment'],
  ['Hourly heatmap', 'hourly_heatmap'],
  ['Profit by product', 'profit'],
  ['Profit & loss per branch', 'pnl'],
  ['Stock on hand', 'stock_on_hand'],
  ['Stock valuation', 'stock_valuation'],
  ['Low stock', 'low_stock'],
  ['Transfers', 'transfers'],
  ['Expenses', 'expenses'],
  ['Tax (GRA)', 'tax'],
  ['Shift Z-reports', 'shift_z'],
];

const q = (s) => String(s).replace(/"/g, '""');

export function powerQueryFile({ shopName = 'Shop', token = '', apiBase } = {}) {
  const base = apiBase || `${window.location.origin}/api`;
  const rows = FEED_REPORTS.map(([label, key]) => `        {"${q(label)}", "${key}"}`).join(',\n');
  return `// SaaS POS — Power BI / Excel Power Query feed for ${shopName.replace(/[\r\n]/g, ' ')}
// Power BI Desktop: Get Data > Blank Query > Advanced Editor > paste this file > Done.
// Excel: Data > Get Data > From Other Sources > Blank Query > Advanced Editor.
// Click "Table" in the Data column (or right-click > Add as New Query) to load a report.
// When asked how to connect, choose Anonymous: the API key below is sent as a header.
// Keep this file private: the key reads your shop's reports. Revoke it in Shop settings > API keys.
let
    ApiBase  = "${q(base)}",
    ApiKey   = "${q(token || 'PASTE_YOUR_pos_ak_KEY_HERE')}",
    DaysBack = 365,
    ToDate   = Date.From(DateTime.LocalNow()),
    FromDate = Date.AddDays(ToDate, -(DaysBack - 1)),

    TypeOf = (t as text) as type =>
        if t = "money" or t = "qty" or t = "pct" then type number
        else if t = "int" then Int64.Type
        else if t = "date" then type date
        else if t = "datetime" then type datetimezone
        else type text,

    GetReport = (key as text) as table =>
        let
            Response  = Json.Document(Web.Contents(ApiBase, [
                            RelativePath = "v1/reports/" & key,
                            Query = [from = Date.ToText(FromDate, "yyyy-MM-dd"), to = Date.ToText(ToDate, "yyyy-MM-dd")],
                            Headers = [Authorization = "Bearer " & ApiKey, Accept = "application/json"]
                        ])),
            Data      = Response[data],
            Columns   = Data[columns],
            Names     = List.Transform(Columns, each [key]),
            Raw       = if List.IsEmpty(Data[rows]) then #table(Names, {})
                        else Table.FromRecords(Data[rows], Names, MissingField.UseNull),
            Typed     = Table.TransformColumnTypes(Raw, List.Transform(Columns, each {[key], TypeOf([type])}), "en-US"),
            MoneyCols = List.Transform(List.Select(Columns, each [type] = "money"), each [key]),
            Cedis     = Table.TransformColumns(Typed, List.Transform(MoneyCols, (c) => {c, (v) => if v = null then null else v / 100, type number})),
            Labelled  = Table.RenameColumns(Cedis, List.Transform(Columns, each {[key], [label]}))
        in
            Labelled,

    Reports = {
${rows}
    },
    Feed = Table.FromRows(List.Transform(Reports, each {_{0}, _{1}, GetReport(_{1})}), {"Report", "Key", "Data"})
in
    Feed
`;
}

export function saveText(name, text, type = 'text/plain;charset=utf-8') {
  const url = URL.createObjectURL(new Blob([text], { type }));
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
