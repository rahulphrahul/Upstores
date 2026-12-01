import React, { useEffect, useState } from "react";
import { ArrowDownToLine, ArrowLeft, BarChart3, CalendarDays, Search } from "lucide-react";
import { getExecutivesReport, getReportData } from "../../service/apiService";
import "./Reports.css";

const currency = (amount) => `₹${Number(amount).toLocaleString("en-IN")}`;
const merchantTypeLabel = (type) => `${type || ""}`.charAt(0).toUpperCase() + `${type || ""}`.slice(1).toLowerCase();
const reportLabels = { sales: "Sales report", transactions: "Transaction report", executives: "Executives report" };

const csvCell = (value) => {
  let cell = value === null || value === undefined ? "" : String(value);
  if (/^[=+\-@]/.test(cell)) cell = `'${cell}`;
  return `"${cell.replace(/"/g, '""')}"`;
};

const downloadCsv = (filename, columns, data) => {
  const content = [columns, ...data].map((row) => row.map(csvCell).join(",")).join("\r\n");
  const blob = new Blob(["\uFEFF", content], { type: "text/csv;charset=utf-8;" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
};

function Reports() {
  const [report, setReport] = useState("sales");
  const [search, setSearch] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [selectedMerchant, setSelectedMerchant] = useState(null);
  const [selectedExecutive, setSelectedExecutive] = useState(null);
  const [executiveDetails, setExecutiveDetails] = useState(null);
  const [refreshKey, setRefreshKey] = useState(0);
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const exportReport = () => {
    if (report === "executives" && selectedExecutive) {
      const slug = (selectedExecutive.name || "executive").toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "");
      downloadCsv(`${slug}-merchant-details.csv`, ["Merchant type", "Merchant name", "Phone", "Email", "Current wallet", "Status", "Created"], rows.map((row) => [merchantTypeLabel(row.merchant_type), row.merchant_name, row.phone, row.email, row.wallet, row.status, row.created_at]));
      return;
    }

    if (report === "executives") {
      downloadCsv("executives-report.csv", ["Executive name", "Phone", "Shops", "Services", "Sellers", "Admin points"], rows.map((row) => [row.name, row.phone, row.shops_count, row.services_count, row.sellers_count, row.admin_points]));
      return;
    }

    if (selectedMerchant) {
      const merchantSlug = selectedMerchant.merchant.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "");
      downloadCsv(`${merchantSlug || "merchant"}-transactions.csv`, ["Date", "Customer name", "Customer phone", "Purchase amount", "Points debited", "Status"], rows.map((row) => [row.date, row.customer_name || "Guest", row.customer_phone || "", row.purchase_amount, row.points_debited, row.status]));
      return;
    }

    if (report === "sales") {
      downloadCsv("sales-report.csv", ["Merchant name", "Merchant type", "Current wallet", "Approved purchases", "Declined purchases", "Pending purchases", "Commission (%)"], rows.map((row) => [row.merchant, merchantTypeLabel(row.type), row.wallet, row.approved, row.declined, row.pending, row.discount]));
      return;
    }

    downloadCsv("transaction-report.csv", ["Merchant name", "Merchant type", "Current wallet", "Direction", "Amount", "Date", "Fixed percentage (%)"], rows.map((row) => [row.merchant, merchantTypeLabel(row.type), row.wallet, String(row.direction).toLowerCase() === "credit" ? "Credited" : "Debited", row.amount, row.date, row.percentage]));
  };

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError("");
    const request = report === "executives"
      ? getExecutivesReport({ executiveId: selectedExecutive?.id, search })
      : getReportData({
        report: selectedMerchant ? "merchant-transactions" : report,
        search,
        from: report === "transactions" ? from : "",
        to: report === "transactions" ? to : "",
        merchantType: selectedMerchant?.type,
        merchantId: selectedMerchant?.merchant_id,
      });
    request
      .then((data) => {
        if (!active) return;
        if (report === "executives" && selectedExecutive) {
          setExecutiveDetails(data.executive);
          setRows(data.merchants || []);
        } else {
          setExecutiveDetails(null);
          setRows(data || []);
        }
      })
      .catch((requestError) => { if (active) { setRows([]); setError(requestError.message); } })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [report, search, from, to, selectedMerchant, selectedExecutive, refreshKey]);

  return (
    <section className="reports-page">
      <header className="reports-heading">
        <div>
          <span className="reports-eyebrow">ADMINISTRATION / INSIGHTS</span>
          <h1>Reports</h1>
          <p>Review merchant sales and wallet transactions.</p>
        </div>
        <div className="reports-heading-icon"><BarChart3 size={22} /></div>
      </header>

      <div className="reports-workspace">
        <aside className="reports-list" aria-label="Report list">
          <span className="reports-list-label">AVAILABLE REPORTS</span>
          {Object.entries(reportLabels).map(([key, label]) => (
            <button key={key} className={`reports-list-item ${report === key ? "selected" : ""}`} onClick={() => { setRows([]); setReport(key); setSelectedMerchant(null); setSelectedExecutive(null); setExecutiveDetails(null); setSearch(""); setRefreshKey((current) => current + 1); }}>
              <span className="reports-list-mark"><BarChart3 size={17} /></span>
              <span>{label}</span>
              <span className="reports-list-chevron">›</span>
            </button>
          ))}
          <div className="reports-note">Report data is loaded from the merchant, purchase, and transaction records.</div>
        </aside>

        <div className="reports-content">
          <div className="reports-content-heading">
            <div>
              {(selectedMerchant || (report === "executives" && selectedExecutive)) && <button type="button" className="reports-back" onClick={() => { setRows([]); if (selectedMerchant) setSelectedMerchant(null); if (report === "executives") { setSelectedExecutive(null); setExecutiveDetails(null); } setSearch(""); }}><ArrowLeft size={14} /> {report === "executives" ? "Back to executives report" : "Back to sales report"}</button>}
              <span className="reports-eyebrow">{selectedMerchant ? "MERCHANT PURCHASE DETAILS" : selectedExecutive ? "EXECUTIVE MERCHANT DETAILS" : "MERCHANT OVERVIEW"}</span>
              <h2>{selectedMerchant ? `${selectedMerchant.merchant} transactions` : selectedExecutive ? `${selectedExecutive.name || "Executive"} details` : reportLabels[report]}</h2>
            </div>
            <button className="reports-export" type="button" onClick={exportReport} disabled={loading || rows.length === 0}><ArrowDownToLine size={16} /> Download Excel</button>
          </div>
          {selectedMerchant && <div className="reports-merchant-summary">
            <div><span>Merchant type</span><strong>{merchantTypeLabel(selectedMerchant.type)}</strong></div>
            <div><span>Current wallet</span><strong>{currency(selectedMerchant.wallet)}</strong></div>
            <div><span>Approved purchases</span><strong>{currency(selectedMerchant.approved)}</strong></div>
            <div><span>Declined purchases</span><strong>{currency(selectedMerchant.declined)}</strong></div>
            <div><span>Pending purchases</span><strong>{currency(selectedMerchant.pending)}</strong></div>
            <div><span>Commission</span><strong>{selectedMerchant.discount === null ? "—" : `${selectedMerchant.discount}%`}</strong></div>
          </div>}
          {report === "executives" && selectedExecutive && executiveDetails && <div className="reports-merchant-summary reports-executive-summary">
            <div><span>Executive name</span><strong>{executiveDetails.name || "—"}</strong></div>
            <div><span>Phone</span><strong>{executiveDetails.phone || "—"}</strong></div>
            <div><span>Shops</span><strong>{executiveDetails.shops_count}</strong></div>
            <div><span>Services</span><strong>{executiveDetails.services_count}</strong></div>
            <div><span>Sellers</span><strong>{executiveDetails.sellers_count}</strong></div>
            <div><span>Admin points</span><strong>{Number(executiveDetails.admin_points || 0).toLocaleString("en-IN")}</strong></div>
          </div>}
          <div className="reports-toolbar">
            <label className="reports-search"><Search size={16} /><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder={selectedMerchant ? "Search customer name or phone" : selectedExecutive ? "Search merchants" : report === "executives" ? "Search executives" : "Search merchants"} /></label>
            {!selectedMerchant && report === "transactions" && <div className="reports-dates"><label><CalendarDays size={15} /><span>From</span><input aria-label="From date" type="date" value={from} onChange={(event) => setFrom(event.target.value)} /></label><label><CalendarDays size={15} /><span>To</span><input aria-label="To date" type="date" value={to} onChange={(event) => setTo(event.target.value)} /></label></div>}
          </div>

          <div className="reports-table-wrap">
            {loading ? <div className="reports-empty">Loading report data…</div> : error ? <div className="reports-empty">{error}</div> : report === "executives" && selectedExecutive ? <table className="reports-table">
              <thead><tr><th>Merchant type</th><th>Merchant name</th><th>Phone</th><th>Email</th><th>Current wallet</th><th>Status</th><th>Added date</th></tr></thead>
              <tbody>{rows.map((row, index) => <tr key={`${row.merchant_type}-${row.merchant_name}-${index}`}><td><span className={`merchant-type ${row.merchant_type}`}>{merchantTypeLabel(row.merchant_type)}</span></td><td className="merchant-cell">{row.merchant_name}</td><td>{row.phone || "—"}</td><td>{row.email || "—"}</td><td>{currency(row.wallet)}</td><td><span className={`purchase-status ${String(row.status || "").toLowerCase()}`}>{row.status || "—"}</span></td><td>{row.created_at ? new Date(row.created_at).toLocaleDateString("en-IN", { day: "2-digit", month: "short", year: "numeric" }) : "—"}</td></tr>)}</tbody>
            </table> : report === "executives" ? <table className="reports-table">
              <thead><tr><th>Executive name</th><th>Phone</th><th>Shops</th><th>Services</th><th>Sellers</th><th>Admin points</th></tr></thead>
              <tbody>{rows.map((row) => <tr key={row.id} className="reports-clickable-row" tabIndex="0" role="button" aria-label={`View ${row.name || "executive"} details`} onClick={() => { setRows([]); setExecutiveDetails(null); setSelectedExecutive(row); setSearch(""); }} onKeyDown={(event) => { if (event.key === "Enter" || event.key === " ") { event.preventDefault(); setRows([]); setExecutiveDetails(null); setSelectedExecutive(row); setSearch(""); } }}><td className="merchant-cell">{row.name || "—"}</td><td>{row.phone || "—"}</td><td>{row.shops_count}</td><td>{row.services_count}</td><td>{row.sellers_count}</td><td className="points-debited">{Number(row.admin_points || 0).toLocaleString("en-IN")}</td></tr>)}</tbody>
            </table> : selectedMerchant ? <table className="reports-table">
              <thead><tr><th>Date</th><th>Customer name</th><th>Customer phone</th><th>Purchase amount</th><th>Points debited</th><th>Status</th></tr></thead>
              <tbody>{rows.map((row) => <tr key={row.purchase_id}><td>{row.date ? new Date(row.date).toLocaleString("en-IN", { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "—"}</td><td className="merchant-cell">{row.customer_name || "Guest"}</td><td>{row.customer_phone || "—"}</td><td>{currency(row.purchase_amount)}</td><td className="points-debited">{Number(row.points_debited || 0).toLocaleString("en-IN")}</td><td><span className={`purchase-status ${String(row.status || "").toLowerCase()}`}>{row.status || "—"}</span></td></tr>)}</tbody>
            </table> : report === "sales" ? <table className="reports-table">
              <thead><tr><th rowSpan="2">Merchant name</th><th rowSpan="2">Merchant type</th><th rowSpan="2">Current wallet</th><th className="purchase-group" colSpan="3">Total purchase amount</th><th rowSpan="2">Commission</th></tr><tr><th>Approved</th><th>Declined</th><th>Pending</th></tr></thead>
              <tbody>{rows.map((row, index) => <tr key={`${row.type}-${row.merchant}-${index}`} className="reports-clickable-row" tabIndex="0" role="button" aria-label={`View ${row.merchant} transactions`} onClick={() => { setRows([]); setSelectedMerchant(row); setSearch(""); }} onKeyDown={(event) => { if (event.key === "Enter" || event.key === " ") { event.preventDefault(); setRows([]); setSelectedMerchant(row); setSearch(""); } }}><td className="merchant-cell">{row.merchant}</td><td><span className={`merchant-type ${row.type?.toLowerCase() || ""}`}>{merchantTypeLabel(row.type)}</span></td><td>{currency(row.wallet)}</td><td>{currency(row.approved)}</td><td>{currency(row.declined)}</td><td>{currency(row.pending)}</td><td>{row.discount === null ? "—" : `${row.discount}%`}</td></tr>)}</tbody>
            </table> : <table className="reports-table">
              <thead><tr><th>Merchant name</th><th>Merchant type</th><th>Current wallet</th><th>Credit / debit amount</th><th>Date</th><th>Fixed percentage</th></tr></thead>
              <tbody>{rows.map((row, index) => { const credited = String(row.direction).toLowerCase() === "credit"; return <tr key={`${row.merchant}-${row.date}-${index}`}><td className="merchant-cell">{row.merchant}</td><td><span className={`merchant-type ${row.type.toLowerCase()}`}>{merchantTypeLabel(row.type)}</span></td><td>{currency(row.wallet)}</td><td><span className={`transaction-amount ${credited ? "credited" : "debited"}`}>{credited ? "+" : "−"}{currency(row.amount)}<small>{credited ? "Credited" : "Debited"}</small></span></td><td>{new Date(row.date).toLocaleDateString("en-IN", { day: "2-digit", month: "short", year: "numeric" })}</td><td>{row.percentage}%</td></tr>; })}</tbody>
            </table>}
            {!loading && !error && rows.length === 0 && <div className="reports-empty">No reports match your search or date range.</div>}
          </div>
          <div className="reports-table-footer">Showing <strong>{rows.length}</strong> records <span>Live report data</span></div>
        </div>
      </div>
    </section>
  );
}

export default Reports;
