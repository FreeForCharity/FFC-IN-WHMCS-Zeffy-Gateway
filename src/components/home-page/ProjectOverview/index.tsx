import React from 'react'

const REPO_URL = 'https://github.com/FreeForCharity/FFC-IN-WHMCS-Zeffy-Gateway'

const steps = [
  {
    title: 'Pay with Zeffy',
    body: 'Every invoice that uses the Zeffy payment method shows a button that opens your organization’s own Zeffy page, such as a membership, ticketing or donation form.',
  },
  {
    title: 'Automatic reconciliation',
    body: 'Once a day on the WHMCS cron, the module reads new Zeffy payments with your API key and matches each one to an unpaid invoice by the client’s linked Zeffy contact or the payer’s email, and the exact amount, oldest invoice first.',
  },
  {
    title: 'Product links',
    body: 'Tell the module which Zeffy rate pays which WHMCS product. Invoices for that product show its Zeffy page, and only a payment for one of its rates can pay them.',
  },
  {
    title: 'Client panel',
    body: 'Each client’s page in WHMCS admin shows what they have paid on Zeffy, any recurring plan, and the latest payments with the invoice each one paid.',
  },
  {
    title: 'Run it now',
    body: 'A dashboard widget shows the last run, what was paid and what needs review, with a button to run the reconcile on demand.',
  },
  {
    title: 'Nothing guessed',
    body: 'A payment from an unknown email, an email shared by two clients, or an amount that matches no invoice is logged as “Needs review” for a person to handle. A Zeffy payment is never applied twice.',
  },
]

const values = [
  'Zeffy charges nonprofits no platform or processing fees, so the organization keeps 100% of every payment.',
  'No card processor contract, gateway subscription or PCI compliance fees for the WHMCS install.',
  'Invoices stay accurate in WHMCS without anyone copying payments across by hand.',
  'Free and open source under the Apache License 2.0, so any nonprofit running WHMCS can use, check and improve it.',
]

const ProjectOverview = () => {
  return (
    <div id="about" className="py-[50px] px-[20px] max-w-[960px] mx-auto">
      <h1
        className="font-[400] text-[40px] lg:text-[48px] tracking-[0] text-center mb-[20px]"
        id="faustina-font"
      >
        Zeffy Payments for WHMCS
      </h1>
      <p className="text-[18px] text-center mb-[40px]">
        A free, open-source payment method that lets nonprofits on WHMCS collect payments through
        Zeffy, the free fundraising and payments platform, and keeps invoices marked paid
        automatically. A project of Free For Charity.
      </p>

      <h2 className="text-[28px] font-[600] mb-[20px]">What it does</h2>
      <div className="grid gap-[20px] md:grid-cols-3 mb-[40px]">
        {steps.map((s) => (
          <div key={s.title} className="border rounded-[12px] p-[20px]">
            <h3 className="text-[20px] font-[600] mb-[10px]">{s.title}</h3>
            <p>{s.body}</p>
          </div>
        ))}
      </div>

      <h2 className="text-[28px] font-[600] mb-[20px]">Why it matters</h2>
      <ul className="list-disc pl-[24px] mb-[40px] space-y-[8px]">
        {values.map((v) => (
          <li key={v}>{v}</li>
        ))}
      </ul>

      <h2 className="text-[28px] font-[600] mb-[20px]">Get it</h2>
      <p className="mb-[10px]">
        Download the module, installation steps and source code on GitHub. It works with WHMCS 8 and
        9 on PHP 8.1 or newer.
      </p>
      <p className="mb-[20px]">
        <a
          href={REPO_URL}
          className="inline-block rounded-[8px] px-[20px] py-[10px] bg-[#2a6f3b] text-white"
        >
          View on GitHub
        </a>
      </p>
      <p className="text-[14px]">
        Zeffy’s API is read-only, so the module cannot charge a card itself: clients pay on Zeffy
        and the module records the payment. Not affiliated with or endorsed by Zeffy.
      </p>
    </div>
  )
}

export default ProjectOverview
