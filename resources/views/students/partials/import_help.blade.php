<div class="alert alert-info">
    <strong>One row per student, with these column names in the first row:</strong>
    <ul class="mb-0">
        <li><code>admission_no</code>, <code>first_name</code>, <code>middle_name</code> (optional), <code>last_name</code>.</li>
        <li><code>gender</code>: <code>male</code> or <code>female</code> (M/F also work). <code>date_of_birth</code>: <code>2011-05-15</code> or <code>15/05/2011</code>. Both are required.</li>
        <li><code>class</code>: the class name as in ShulePRO, for example <code>Form 1</code>.</li>
        <li><code>guardian_phone</code>, <code>guardian_name</code>, <code>guardian_relation</code>: the student joins the guardian with that number (brothers and sisters share one), or a new guardian is made. Without a name the guardian is called "Mzazi wa &lt;student&gt;" until the parent registers on the school website.</li>
        <li><code>academic_session</code>: leave empty for the current session.</li>
        <li>The older ID columns (<code>class_id</code>, <code>guardian_id</code>, <code>academic_session_id</code>, <code>dormitory_id</code>) still work. Rows with mistakes are listed and the others are saved.</li>
    </ul>
</div>
