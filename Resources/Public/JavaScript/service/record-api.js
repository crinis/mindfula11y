import AjaxDataHandler from "@typo3/backend/ajax-data-handler.js";
class RecordApi {
  async updateField(record, value) {
    await this.updateFields(record.tableName, record.uid, { [record.columnName]: value });
  }
  async updateFields(tableName, uid, fields) {
    const result = await AjaxDataHandler.process({
      data: {
        [tableName]: {
          [uid]: fields
        }
      }
    });
    if (result.hasErrors) {
      throw new Error(`DataHandler reported errors updating ${tableName}:${uid}`);
    }
  }
}
export {
  RecordApi
};
